<?php

namespace Crater\Services\Accounting;

use Crater\Models\Account;

/**
 * Maps system keys (what the posting rules talk about) to the company's chart of accounts.
 */
class AccountResolver
{
    public const KEYS = [
        'cash' => '1100',
        'bank' => '1110',
        'undeposited' => '1120',
        'ar' => '1200',
        'input_gst' => '1300',
        'prepayments' => '1310',
        'ap' => '2100',
        'cgst_payable' => '2200',
        'sgst_payable' => '2210',
        'igst_payable' => '2220',
        'tds_payable' => '2230',
        'other_tax_payable' => '2240',
        'owner_equity' => '3100',
        'retained_earnings' => '3200',
        'opening_balance_equity' => '3900',
        'sales' => '4100',
        'other_income' => '4900',
        'discounts' => '4910',
        'rounding' => '4950',
        'cost_of_goods' => '5100',
        'expense_default' => '5900',
    ];

    /** @var array<string, Account> */
    protected static $cache = [];

    public static function system(int $companyId, string $key): Account
    {
        if (! isset(self::KEYS[$key])) {
            throw new LedgerException("Unknown system account key '{$key}'.");
        }

        return self::byCode($companyId, self::KEYS[$key]);
    }

    public static function byCode(int $companyId, string $code): Account
    {
        $cacheKey = $companyId.':'.$code;

        if (! isset(self::$cache[$cacheKey])) {
            $account = Account::where('company_id', $companyId)->where('code', $code)->first();

            if (! $account) {
                // Companies created before the ledger existed get the default chart on first use.
                app(ChartOfAccountsSeeder::class)->seed($companyId);
                $account = Account::where('company_id', $companyId)->where('code', $code)->first();
            }

            if (! $account) {
                throw new LedgerException("Account {$code} does not exist in this company's chart of accounts.");
            }

            self::$cache[$cacheKey] = $account;
        }

        return self::$cache[$cacheKey];
    }

    public static function flush(): void
    {
        self::$cache = [];
    }
}
