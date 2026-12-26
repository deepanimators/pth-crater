<?php

namespace Crater\Services\Accounting;

use Crater\Models\Account;
use Crater\Models\BankAccount;
use Illuminate\Support\Facades\DB;

class BankAccountService
{
    /**
     * Create a bank account and (unless an existing ledger account is given) its own leaf ledger account.
     *
     * Ledger accounts are siblings under 1000 Assets (1130-1199 bank, 1101-1109 cash), never children of
     * 1110 Bank / 1100 Cash: those system accounts are posting targets for payments and expenses, and an
     * account that gains sub-accounts becomes a non-postable group.
     */
    public function create(int $companyId, array $data): BankAccount
    {
        return DB::transaction(function () use ($companyId, $data) {
            $kind = ($data['kind'] ?? 'bank') === 'cash' ? 'cash' : 'bank';

            if (! empty($data['account_id'])) {
                $ledger = Account::where('company_id', $companyId)->findOrFail($data['account_id']);
                $this->assertLinkable($ledger);
            } else {
                $ledger = $this->createLedgerAccount($companyId, $data['name'], $kind);
            }

            return BankAccount::create([
                'company_id' => $companyId,
                'account_id' => $ledger->id,
                'name' => $data['name'],
                'institution' => $data['institution'] ?? null,
                'last4' => isset($data['last4']) ? substr(preg_replace('/\D/', '', (string) $data['last4']), -4) ?: null : null,
                'currency_id' => $data['currency_id'] ?? null,
                'provider' => $data['provider'] ?? 'manual',
                'provider_item_id' => $data['provider_item_id'] ?? null,
                'provider_account_id' => $data['provider_account_id'] ?? null,
                'is_active' => $data['is_active'] ?? true,
            ]);
        });
    }

    public function assertLinkable(Account $ledger, ?int $ignoreBankAccountId = null): void
    {
        if ($ledger->type !== 'asset' || ! in_array($ledger->subtype, ['bank', 'cash', 'other_current_asset'], true)) {
            throw new LedgerException('A bank account must be linked to a bank, cash or current-asset account.');
        }

        if (Account::where('parent_id', $ledger->id)->exists()) {
            throw new LedgerException('This account has sub-accounts and cannot receive postings; link a leaf account.');
        }

        $taken = BankAccount::where('company_id', $ledger->company_id)
            ->where('account_id', $ledger->id)
            ->when($ignoreBankAccountId, function ($q) use ($ignoreBankAccountId) {
                $q->where('id', '!=', $ignoreBankAccountId);
            })->exists();

        if ($taken) {
            throw new LedgerException('Another bank account already uses this ledger account.');
        }
    }

    protected function createLedgerAccount(int $companyId, string $name, string $kind): Account
    {
        // Serialise code allocation per company (same lock the ledger uses for JE numbers): two concurrent creates
        // (double click, two tabs) used to pick the same free code and the loser failed with a unique violation -> HTTP 500.
        DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');

        $parent = AccountResolver::byCode($companyId, '1000');
        [$from, $to] = $kind === 'cash' ? [1101, 1109] : [1130, 1199];

        $used = Account::where('company_id', $companyId)->whereBetween('code', [(string) $from, (string) $to])->pluck('code')->all();
        for ($code = $from; $code <= $to; $code++) {
            if (! in_array((string) $code, $used, true)) {
                return Account::create([
                    'company_id' => $companyId,
                    'parent_id' => $parent->id,
                    'code' => (string) $code,
                    'name' => mb_substr($name, 0, 255),
                    'type' => 'asset',
                    'subtype' => $kind,
                    'is_system' => false,
                    'is_active' => true,
                    'description' => ucfirst($kind).' account created with the bank account.',
                ]);
            }
        }

        throw new LedgerException('No free ledger account codes left; link an existing ledger account instead.');
    }
}
