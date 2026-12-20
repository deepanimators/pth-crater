<?php

namespace Crater\Services\Accounting;

use Crater\Models\Account;
use Crater\Models\CompanySetting;
use Illuminate\Support\Facades\DB;

/**
 * Default chart of accounts for an Indian SME. Idempotent per (company_id, code):
 * existing accounts are never modified, missing ones are created.
 */
class ChartOfAccountsSeeder
{
    // code, name, type, subtype, parent code, system
    public const CHART = [
        ['1000', 'Assets', 'asset', 'group', null, true],
        ['1100', 'Cash', 'asset', 'cash', '1000', true],
        ['1110', 'Bank', 'asset', 'bank', '1000', true],
        ['1120', 'Undeposited Funds', 'asset', 'other_current_asset', '1000', true],
        ['1200', 'Accounts Receivable', 'asset', 'accounts_receivable', '1000', true],
        ['1300', 'Input GST', 'asset', 'other_current_asset', '1000', true],
        ['1310', 'Advances & Prepayments', 'asset', 'other_current_asset', '1000', false],
        ['1500', 'Fixed Assets', 'asset', 'group', '1000', false],
        ['1510', 'Computers & Equipment', 'asset', 'fixed_asset', '1500', false],
        ['1520', 'Furniture & Fixtures', 'asset', 'fixed_asset', '1500', false],
        ['2000', 'Liabilities', 'liability', 'group', null, true],
        ['2100', 'Accounts Payable', 'liability', 'accounts_payable', '2000', true],
        ['2200', 'CGST Payable', 'liability', 'tax_payable', '2000', true],
        ['2210', 'SGST Payable', 'liability', 'tax_payable', '2000', true],
        ['2220', 'IGST Payable', 'liability', 'tax_payable', '2000', true],
        ['2230', 'TDS Payable', 'liability', 'tax_payable', '2000', true],
        ['2240', 'Other Taxes Payable', 'liability', 'tax_payable', '2000', true],
        ['2300', 'Other Current Liabilities', 'liability', 'other_current_liability', '2000', false],
        ['3000', 'Equity', 'equity', 'group', null, true],
        ['3100', "Owner's Equity", 'equity', 'equity', '3000', true],
        ['3200', 'Retained Earnings', 'equity', 'retained_earnings', '3000', true],
        ['3900', 'Opening Balance Equity', 'equity', 'equity', '3000', true],
        ['4000', 'Income', 'income', 'group', null, true],
        ['4100', 'Sales', 'income', 'sales', '4000', true],
        ['4900', 'Other Income', 'income', 'other_income', '4000', true],
        ['4910', 'Discounts Given', 'income', 'discounts', '4000', true],
        ['4950', 'Rounding', 'income', 'rounding', '4000', true],
        ['5000', 'Expenses', 'expense', 'group', null, true],
        ['5100', 'Cost of Goods Sold', 'expense', 'cost_of_goods', '5000', true],
        ['5200', 'Operating Expenses', 'expense', 'group', '5000', false],
        ['5210', 'Salaries & Wages', 'expense', 'operating_expense', '5200', false],
        ['5220', 'Rent', 'expense', 'operating_expense', '5200', false],
        ['5230', 'Utilities', 'expense', 'operating_expense', '5200', false],
        ['5240', 'Internet & Hosting', 'expense', 'operating_expense', '5200', false],
        ['5250', 'Software & Subscriptions', 'expense', 'operating_expense', '5200', false],
        ['5260', 'Marketing & Advertising', 'expense', 'operating_expense', '5200', false],
        ['5270', 'Travel & Conveyance', 'expense', 'operating_expense', '5200', false],
        ['5280', 'Professional Fees', 'expense', 'operating_expense', '5200', false],
        ['5290', 'Bank Charges', 'expense', 'operating_expense', '5200', false],
        ['5300', 'Office Supplies', 'expense', 'operating_expense', '5200', false],
        ['5310', 'Insurance', 'expense', 'operating_expense', '5200', false],
        ['5320', 'Depreciation', 'expense', 'operating_expense', '5200', false],
        ['5900', 'Miscellaneous Expenses', 'expense', 'operating_expense', '5000', true],
    ];

    /**
     * @return int number of accounts created
     */
    public function seed(int $companyId): int
    {
        return DB::transaction(function () use ($companyId) {
            $existing = Account::where('company_id', $companyId)->pluck('id', 'code')->all();
            $created = 0;
            $now = now();

            foreach (self::CHART as [$code, $name, $type, $subtype, $parentCode, $system]) {
                if (isset($existing[$code])) {
                    continue;
                }

                $existing[$code] = DB::table('accounts')->insertGetId([
                    'company_id' => $companyId,
                    'parent_id' => $parentCode ? ($existing[$parentCode] ?? null) : null,
                    'code' => $code,
                    'name' => $name,
                    'type' => $type,
                    'subtype' => $subtype,
                    'is_system' => $system,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $created++;
            }

            if (CompanySetting::getSetting('accounting_enabled', $companyId) === null) {
                CompanySetting::setSettings(['accounting_enabled' => 'YES'], $companyId);
            }

            AccountResolver::flush();

            return $created;
        });
    }
}
