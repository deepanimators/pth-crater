<?php

namespace Crater\Http\Controllers\V1\Admin\Accounting;

use Crater\Http\Resources\BankAccountResource;
use Crater\Models\BankAccount;
use Crater\Models\BankTransaction;
use Crater\Services\Accounting\BankAccountService;
use Crater\Services\Accounting\BankImportService;
use Crater\Services\Accounting\LedgerException;
use Crater\Services\Accounting\PlaidClient;
use Crater\Services\Accounting\PlaidWebhookVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * Optional live bank feed. Every action answers 501 {message:'Plaid not configured'} until
 * PLAID_CLIENT_ID / PLAID_SECRET (and PLAID_ENV) are set. Plaid does not cover Indian banks.
 */
class PlaidController extends AccountingController
{
    protected function module(): string
    {
        return 'banking';
    }

    protected function notConfigured()
    {
        return response()->json(['success' => false, 'error' => 'plaid_not_configured', 'message' => 'Plaid not configured'], 501);
    }

    public function linkToken(Request $request, PlaidClient $plaid)
    {
        $this->guard();
        if (! $plaid->configured()) {
            return $this->notConfigured();
        }

        try {
            $res = $plaid->linkToken($this->companyId().'-'.$request->user()->id);
        } catch (LedgerException $e) {
            return $this->fail($e->getMessage(), 'plaid_error', 502);
        }

        return response()->json(['link_token' => $res['link_token'] ?? null, 'expiration' => $res['expiration'] ?? null]);
    }

    public function exchange(Request $request, PlaidClient $plaid, BankAccountService $accounts)
    {
        $this->guard();
        if (! $plaid->configured()) {
            return $this->notConfigured();
        }

        $data = $request->validate([
            'public_token' => ['required', 'string'],
            'bank_account_id' => ['nullable', 'integer'],
            'plaid_account_id' => ['nullable', 'string'],
            'name' => ['nullable', 'string', 'max:255'],
            'institution' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $ex = $plaid->exchange($data['public_token']);
            $list = $plaid->accounts($ex['access_token'])['accounts'] ?? [];
            $pick = collect($list)->firstWhere('account_id', $data['plaid_account_id'] ?? null) ?: ($list[0] ?? null);
            if (! $pick) {
                return $this->fail('Plaid returned no accounts for this login.', 'plaid_no_accounts');
            }

            $attrs = [
                'provider' => 'plaid',
                'provider_item_id' => $ex['item_id'] ?? null,
                'provider_account_id' => $pick['account_id'],
                'access_token_encrypted' => Crypt::encryptString($ex['access_token']),
                'cursor' => null,
                'last4' => $pick['mask'] ?? null,
            ];

            if (! empty($data['bank_account_id'])) {
                $bank = BankAccount::whereCompany()->findOrFail($data['bank_account_id']);
                $bank->update($attrs);
            } else {
                $bank = $accounts->create($this->companyId(), [
                    'name' => $data['name'] ?? ($pick['name'] ?? 'Plaid account'),
                    'institution' => $data['institution'] ?? null,
                    'kind' => ($pick['subtype'] ?? '') === 'cash management' ? 'cash' : 'bank',
                ]);
                $bank->update($attrs);
            }
        } catch (LedgerException $e) {
            return $this->fail($e->getMessage(), 'plaid_error', 502);
        }

        return new BankAccountResource($bank->fresh('ledgerAccount:id,code,name'));
    }

    /** Pull new/changed/removed transactions with the stored cursor (up to 10 pages per call). */
    public function sync(Request $request, PlaidClient $plaid, BankImportService $import)
    {
        $this->guard();
        if (! $plaid->configured()) {
            return $this->notConfigured();
        }

        $data = $request->validate(['bank_account_id' => ['required', 'integer']]);
        $bank = BankAccount::whereCompany()->findOrFail($data['bank_account_id']);
        if ($bank->provider !== 'plaid' || ! $bank->access_token_encrypted) {
            return $this->fail('This bank account is not connected to Plaid.', 'not_connected');
        }

        $token = Crypt::decryptString($bank->access_token_encrypted);
        $cursor = $bank->cursor;
        $totals = ['inserted' => 0, 'duplicates' => 0, 'modified' => 0, 'removed' => 0, 'categorized' => 0];

        try {
            for ($page = 0; $page < 10; $page++) {
                $res = $plaid->sync($token, $cursor);

                $rows = [];
                foreach (array_merge($res['added'] ?? [], $res['modified'] ?? []) as $tx) {
                    if (($tx['account_id'] ?? null) !== $bank->provider_account_id || ! empty($tx['pending'])) {
                        continue;
                    }
                    $rows[] = [
                        'date' => $tx['date'],
                        'description' => $tx['merchant_name'] ?? $tx['name'] ?? '',
                        'amount_minor' => -(int) round($tx['amount'] * 100), // Plaid: positive = money out
                        'external_id' => $tx['transaction_id'],
                    ];
                }

                foreach (array_chunk($rows, 200) as $chunk) {
                    $r = $import->import($bank, $chunk, 'plaid', $request->user()->id);
                    $totals['inserted'] += $r['inserted'];
                    $totals['duplicates'] += $r['duplicates'];
                    $totals['categorized'] += $r['categorized'];
                }

                foreach ($res['removed'] ?? [] as $gone) {
                    $totals['removed'] += BankTransaction::where('bank_account_id', $bank->id)
                        ->where('external_id', $gone['transaction_id'] ?? '')->where('status', 'uncategorized')->delete();
                }

                $cursor = $res['next_cursor'] ?? $cursor;
                if (empty($res['has_more'])) {
                    break;
                }
            }
        } catch (LedgerException $e) {
            $bank->update(['cursor' => $cursor]);

            return $this->fail($e->getMessage(), 'plaid_error', 502);
        }

        $bank->update(['cursor' => $cursor, 'last_synced_at' => now()]);

        return response()->json($totals);
    }

    /**
     * Public Plaid webhook (no session): acknowledged only when the `Plaid-Verification` JWT proves it came from Plaid
     * and matches the body; otherwise 401 (fail closed). It carries nothing into the books: syncing stays a user action.
     */
    public function webhook(Request $request, PlaidClient $plaid, PlaidWebhookVerifier $verifier)
    {
        if (! $plaid->configured()) {
            return $this->notConfigured();
        }

        if (! $verifier->verify($request->header('Plaid-Verification'), $request->getContent())) {
            return response()->json(['success' => false, 'error' => 'invalid_signature'], 401);
        }

        return response()->json(['success' => true]);
    }
}
