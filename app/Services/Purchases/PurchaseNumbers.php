<?php

namespace Crater\Services\Purchases;

use Crater\Models\CompanySetting;
use Crater\Services\SerialNumberFormatter;
use Illuminate\Support\Facades\DB;

/**
 * Document numbers for bills, bill payments and vendor estimates. Same placeholder syntax as
 * invoices ({{SERIES:BILL}}{{DELIMITER:-}}{{SEQUENCE:6}}{{DELIMITER:/}}{{DATE_FORMAT:m}}...), own sequence per
 * table and company. Call inside a DB transaction that has locked the company row.
 */
class PurchaseNumbers
{
    public const DEFAULTS = [
        'bill' => ['bills', 'bill_number', 'bill_number_format', '{{SERIES:BILL}}{{DELIMITER:-}}{{SEQUENCE:6}}{{DELIMITER:/}}{{DATE_FORMAT:m}}{{DELIMITER:/}}{{DATE_FORMAT:Y}}'],
        'bill_payment' => ['bill_payments', 'payment_number', 'bill_payment_number_format', '{{SERIES:PAYOUT}}{{DELIMITER:-}}{{SEQUENCE:6}}'],
        'vendor_estimate' => ['vendor_estimates', 'estimate_number', 'vendor_estimate_number_format', '{{SERIES:VEST}}{{DELIMITER:-}}{{SEQUENCE:6}}'],
        // sales notes share one sequence (like INV/BOS): CN-000001/12/2026, DN-000002/12/2026
        'credit_note' => ['sales_notes', 'note_number', 'credit_note_number_format', '{{SERIES:CN}}{{DELIMITER:-}}{{SEQUENCE:6}}{{DELIMITER:/}}{{DATE_FORMAT:m}}{{DELIMITER:/}}{{DATE_FORMAT:Y}}'],
        'debit_note' => ['sales_notes', 'note_number', 'debit_note_number_format', '{{SERIES:DN}}{{DELIMITER:-}}{{SEQUENCE:6}}{{DELIMITER:/}}{{DATE_FORMAT:m}}{{DELIMITER:/}}{{DATE_FORMAT:Y}}'],
    ];

    /**
     * @return array{0:string,1:int} [number, sequence]
     */
    public static function next(string $kind, int $companyId): array
    {
        [$table, $column, $settingKey, $default] = self::DEFAULTS[$kind];

        $sequence = (int) DB::table($table)->where('company_id', $companyId)->max('sequence_number') + 1;
        $format = request()->has('format') ? request()->format : (CompanySetting::getSetting($settingKey, $companyId) ?: $default);

        $number = '';
        foreach (SerialNumberFormatter::getPlaceholders($format) as $placeholder) {
            $value = $placeholder['value'];
            switch ($placeholder['name']) {
                case 'SEQUENCE':
                    $number .= str_pad((string) $sequence, (int) ($value ?: 6), '0', STR_PAD_LEFT);

                    break;
                case 'DATE_FORMAT':
                    $number .= date($value ?: 'Y');

                    break;
                case 'RANDOM_SEQUENCE':
                    $len = (int) ($value ?: 6);
                    $number .= substr(bin2hex(random_bytes($len)), 0, $len);

                    break;
                default:
                    $number .= $value;
            }
        }

        // never collide with an existing number (manual numbers, imports)
        $candidate = $number;
        $i = 0;
        while (DB::table($table)->where('company_id', $companyId)->where($column, $candidate)->exists()) {
            $i++;
            $candidate = $number.'-'.$i;
        }

        return [$candidate, $sequence];
    }
}
