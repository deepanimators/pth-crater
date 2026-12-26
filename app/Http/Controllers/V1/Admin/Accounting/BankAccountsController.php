<?php

namespace Crater\Http\Controllers\V1\Admin\Accounting;

use Crater\Http\Resources\BankAccountResource;
use Crater\Models\Account;
use Crater\Models\BankAccount;
use Crater\Models\BankTransaction;
use Crater\Services\Accounting\BankAccountService;
use Crater\Services\Accounting\BankImportService;
use Crater\Services\Accounting\BankReconciliationService;
use Crater\Services\Accounting\LedgerException;
use Crater\Services\Accounting\Parsers\Normalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BankAccountsController extends AccountingController
{
    protected function module(): string
    {
        return 'banking';
    }

    public function index(Request $request, BankReconciliationService $recon)
    {
        $this->guard();

        $accounts = BankAccount::with('ledgerAccount:id,code,name')
            ->whereCompany()
            ->when($request->has('is_active') && $request->is_active !== '', function ($q) use ($request) {
                $q->where('is_active', filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN));
            })
            ->orderBy('name')->get();

        $this->decorate($accounts, $recon);

        return BankAccountResource::collection($accounts);
    }

    public function show($id, BankReconciliationService $recon)
    {
        $this->guard();

        $account = BankAccount::with('ledgerAccount:id,code,name')->whereCompany()->findOrFail($id);
        $this->decorate(collect([$account]), $recon);

        return new BankAccountResource($account);
    }

    /**
     * Banking overview: totals + one card per account with its last 3 transactions (few queries, no N+1).
     */
    public function summary(BankReconciliationService $recon)
    {
        $this->guard();

        $accounts = BankAccount::with('ledgerAccount:id,code,name')->whereCompany()->orderBy('name')->get();
        $balances = $recon->ledgerBalances($accounts->pluck('account_id')->all());
        $ids = $accounts->pluck('id')->all();

        $recent = [];
        if ($ids) {
            $rows = DB::select(
                'select id, bank_account_id, txn_date, description, amount, status from (
                    select t.*, row_number() over (partition by bank_account_id order by txn_date desc, id desc) as rn
                    from bank_transactions t where bank_account_id in ('.implode(',', array_map('intval', $ids)).')
                 ) x where rn <= 3 order by bank_account_id, rn'
            );
            foreach ($rows as $r) {
                $recent[$r->bank_account_id][] = [
                    'id' => (int) $r->id, 'txn_date' => $r->txn_date, 'description' => $r->description,
                    'amount' => (int) $r->amount, 'status' => $r->status,
                ];
            }
        }

        $currencies = DB::table('currencies')->whereIn('id', $accounts->pluck('currency_id')->filter()->all() ?: [0])->pluck('code', 'id');
        $recentCount = BankTransaction::whereCompany()->where('txn_date', '>=', now()->subDays(30)->toDateString())->count();

        $cards = $accounts->map(function ($a) use ($balances, $recent, $currencies) {
            return [
                'id' => $a->id,
                'name' => $a->name,
                'institution' => $a->institution,
                'mask' => $a->last4 ? '**** '.$a->last4 : null,
                'balance' => (int) ($balances[$a->account_id] ?? 0),
                'currency' => $a->currency_id ? ($currencies[$a->currency_id] ?? null) : null,
                'provider' => $a->provider,
                'is_active' => (bool) $a->is_active,
                'last_synced_at' => $a->last_synced_at,
                'ledger_account' => $a->ledgerAccount ? ['id' => $a->ledgerAccount->id, 'code' => $a->ledgerAccount->code, 'name' => $a->ledgerAccount->name] : null,
                'recent_transactions' => $recent[$a->id] ?? [],
            ];
        })->values();

        return response()->json([
            'total_balance' => (int) $cards->where('is_active', true)->sum('balance'),
            'active_accounts' => $cards->where('is_active', true)->count(),
            'recent_transactions_count' => $recentCount,
            'plaid_configured' => app(\Crater\Services\Accounting\PlaidClient::class)->configured(),
            'plaid_managed_by_tuc_now' => app(\Crater\Services\Accounting\PlaidClient::class)->managedByHub(),
            'accounts' => $cards,
        ]);
    }

    public function store(Request $request, BankAccountService $service)
    {
        $this->guard();

        $data = $request->validate($this->rules());

        // A ledger account of another company (or a non-existent one) is a client error, not a 500.
        if (! empty($data['account_id']) && ! Account::where('company_id', $this->companyId())->whereKey($data['account_id'])->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['account_id' => ['The selected ledger account is invalid.']]);
        }

        // KNOWN ISSUE (audit F7 / P1-5, root cause NOT confirmed): on the pooled Neon (pgbouncer, transaction
        // pooling) host, creating a bank account failed. Diagnostics (commits 780a622c..247de9a1, since removed)
        // pointed at server-side prepared statements across statements inside one transaction (suspected
        // `DEALLOCATE pdo_stmt_...` / prepared-statement name reuse behind pgbouncer) but no commit records a
        // confirmed cause or fix. No PDO option was changed because that would affect every query; candidates
        // to try on the Neon test branch: `PDO::ATTR_EMULATE_PREPARES => true` in the pgsql `options`, or run
        // ledger writes on the unpooled host. See docs/enterprise-platform/00-enterprise-platform-master-plan.md P1-5.
        try {
            $account = $service->create($this->companyId(), $data);
        } catch (LedgerException $e) {
            return $this->fail($e->getMessage());
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            // unknown / foreign ledger account_id: a client error, not a server failure
            return $this->fail('The selected ledger account does not exist.', 'ledger_account_not_found');
        } catch (\Throwable $e) {
            // Vercel keeps only the stack tail of an exception; one short line keeps the cause readable.
            error_log('bank-account create failed: '.get_class($e).': '.substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 400).' @ '.basename($e->getFile()).':'.$e->getLine());

            return response()->json(['success' => false, 'error' => 'bank_account_create_failed', 'message' => 'The bank account could not be saved. Please try again; if it keeps failing contact support.'], 500);
        }

        return new BankAccountResource($account->load('ledgerAccount:id,code,name'));
    }

    public function update($id, Request $request, BankAccountService $service)
    {
        $this->guard();

        $account = BankAccount::whereCompany()->findOrFail($id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'institution' => ['nullable', 'string', 'max:255'],
            'last4' => ['nullable', 'string', 'max:10'],
            'currency_id' => ['nullable', 'integer', 'exists:currencies,id'],
            'is_active' => ['nullable', 'boolean'],
            'account_id' => ['nullable', 'integer'],
            'statement_closing_balance' => ['nullable', 'numeric'],
            'statement_closing_date' => ['nullable', 'date'],
        ]);

        if (isset($data['last4'])) {
            $data['last4'] = substr(preg_replace('/\D/', '', $data['last4']), -4) ?: null;
        }
        if (array_key_exists('statement_closing_balance', $data)) {
            // major units as printed on the statement -> minor units
            $data['statement_closing_balance'] = $data['statement_closing_balance'] === null ? null : Normalizer::parseMoney((string) $data['statement_closing_balance']);
        }
        if (! empty($data['account_id']) && (int) $data['account_id'] !== (int) $account->account_id) {
            try {
                $ledger = Account::where('company_id', $this->companyId())->findOrFail($data['account_id']);
                $service->assertLinkable($ledger, $account->id);
            } catch (LedgerException $e) {
                return $this->fail($e->getMessage());
            }
        } else {
            unset($data['account_id']);
        }

        $account->update($data);

        return new BankAccountResource($account->fresh('ledgerAccount:id,code,name'));
    }

    public function destroy($id)
    {
        $this->guard();

        $account = BankAccount::whereCompany()->findOrFail($id);

        if ($account->transactions()->exists()) {
            return $this->fail('This bank account has transactions. Deactivate it instead of deleting it.', 'bank_account_in_use');
        }

        DB::transaction(function () use ($account) {
            $ledger = Account::where('company_id', $account->company_id)->find($account->account_id);
            $account->delete();

            // drop the ledger account we created for it when it is unused
            if ($ledger && ! $ledger->is_system
                && ! $ledger->lines()->exists()
                && ! Account::where('parent_id', $ledger->id)->exists()
                && ! BankAccount::where('account_id', $ledger->id)->exists()) {
                $ledger->delete();
            }
        });

        return response()->json(['success' => true]);
    }

    /** Detect columns and show a sample of a pasted CSV/OFX statement (text <= ~45 KB). Nothing is saved. */
    public function importPreview($id, Request $request, BankImportService $import)
    {
        $this->guard();
        BankAccount::whereCompany()->findOrFail($id);

        $data = $request->validate([
            'text' => ['required', 'string', 'max:45000'],
            'format' => ['nullable', 'in:csv,ofx'],
            'mapping' => ['nullable', 'array'],
        ]);

        return response()->json($import->preview($data['text'], $data['format'] ?? null, $data['mapping'] ?? null));
    }

    /**
     * Import normalised rows (<= 500 rows and <= 40 KB per request: the hosting edge rejects bigger bodies),
     * or a small pasted statement as `text`. Row amounts are in MAJOR units as printed by the bank.
     */
    public function import($id, Request $request, BankImportService $import)
    {
        $this->guard();

        $account = BankAccount::whereCompany()->findOrFail($id);
        $data = $request->validate([
            'rows' => ['required_without:text', 'array', 'max:'.BankImportService::MAX_ROWS],
            'text' => ['required_without:rows', 'string', 'max:45000'],
            'format' => ['nullable', 'in:csv,ofx'],
            'mapping' => ['nullable', 'array'],
            'source' => ['nullable', 'in:csv,ofx,manual'],
            'closing_balance' => ['nullable', 'string', 'max:40'],
            'closing_date' => ['nullable', 'string', 'max:20'],
            'apply' => ['nullable', 'boolean'],
        ]);

        $rows = $data['rows'] ?? null;
        $closingBalance = $data['closing_balance'] ?? null;
        $closingDate = $data['closing_date'] ?? null;
        $source = $data['source'] ?? 'csv';
        $parseErrors = [];

        if ($rows === null) {
            $preview = $import->preview($data['text'], $data['format'] ?? null, $data['mapping'] ?? null);
            $rows = $preview['rows'];
            $closingBalance = $preview['closing_balance'];
            $closingDate = $preview['closing_date'];
            $source = $preview['format'];
            $parseErrors = array_map(function ($e) {
                return ['row' => $e['line'] ?? null, 'message' => $e['message']];
            }, $preview['errors']);
        }

        try {
            $result = $import->import($account, $rows, $source, $request->user()->id, $data['apply'] ?? true);
        } catch (LedgerException $e) {
            return $this->fail($e->getMessage(), 'import_failed');
        }

        if ($closingBalance !== null) {
            $import->setClosing($account, $closingBalance, $closingDate);
        }
        $result['errors'] = array_merge($parseErrors, $result['errors']);
        unset($result['ids']);

        return response()->json($result);
    }

    public function reconciliation($id, Request $request, BankReconciliationService $recon)
    {
        $this->guard();

        $account = BankAccount::whereCompany()->findOrFail($id);

        return response()->json($recon->report($account, $request->get('as_of')));
    }

    protected function decorate($accounts, BankReconciliationService $recon): void
    {
        $balances = $recon->ledgerBalances($accounts->pluck('account_id')->all());
        $counts = BankTransaction::whereCompany()->where('status', 'uncategorized')
            ->whereIn('bank_account_id', $accounts->pluck('id')->all() ?: [0])
            ->groupBy('bank_account_id')->selectRaw('bank_account_id, count(*) as n')->pluck('n', 'bank_account_id');

        foreach ($accounts as $a) {
            $a->balance = (int) ($balances[$a->account_id] ?? 0);
            $a->uncategorized_count = (int) ($counts[$a->id] ?? 0);
        }
    }

    protected function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'kind' => ['nullable', 'in:bank,cash'],
            'institution' => ['nullable', 'string', 'max:255'],
            'last4' => ['nullable', 'string', 'max:10'],
            'currency_id' => ['nullable', 'integer', 'exists:currencies,id'],
            'provider' => ['nullable', 'in:manual,csv,plaid'],
            'account_id' => ['nullable', 'integer'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
