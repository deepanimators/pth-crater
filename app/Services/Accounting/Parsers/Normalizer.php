<?php

namespace Crater\Services\Accounting\Parsers;

use Carbon\Carbon;

/**
 * Shared cleaning helpers for bank statement lines (Indian formats first).
 */
class Normalizer
{
    protected const MONTHS = [
        'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'sept' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
    ];

    /**
     * dd/mm/yyyy, dd-mm-yyyy, dd.mm.yy, dd-MMM-yy(yy), dd MMM yyyy, yyyy-mm-dd, yyyymmdd[hhmmss] -> Y-m-d.
     * Day-first is assumed for numeric dates (India). Returns null when unparsable.
     */
    public static function parseDate($value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $value = preg_replace('/[T\s]+\d{1,2}:\d{2}(:\d{2})?.*$/', '', $value); // drop time part

        try {
            if (preg_match('/^(\d{4})(\d{2})(\d{2})(\d{6})?(\[.*\])?$/', $value, $m)) {
                return self::build((int) $m[1], (int) $m[2], (int) $m[3]);
            }
            if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $value, $m)) {
                return self::build((int) $m[1], (int) $m[2], (int) $m[3]);
            }
            if (preg_match('/^(\d{1,2})[-\/.\s](\d{1,2})[-\/.\s](\d{2}|\d{4})$/', $value, $m)) {
                return self::build(self::year($m[3]), (int) $m[2], (int) $m[1]);
            }
            if (preg_match('/^(\d{1,2})[-\/.\s]([A-Za-z]{3,9})[-\/.,\s]+(\d{2}|\d{4})$/', $value, $m)) {
                $month = self::MONTHS[strtolower(substr($m[2], 0, 4))] ?? self::MONTHS[strtolower(substr($m[2], 0, 3))] ?? null;

                return $month ? self::build(self::year($m[3]), $month, (int) $m[1]) : null;
            }
            if (preg_match('/^([A-Za-z]{3,9})[-\/.\s]+(\d{1,2}),?[-\/.\s]+(\d{4})$/', $value, $m)) {
                $month = self::MONTHS[strtolower(substr($m[1], 0, 4))] ?? self::MONTHS[strtolower(substr($m[1], 0, 3))] ?? null;

                return $month ? self::build((int) $m[3], $month, (int) $m[2]) : null;
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    protected static function year(string $y): int
    {
        $y = (int) $y;

        return $y < 100 ? ($y < 70 ? 2000 + $y : 1900 + $y) : $y;
    }

    protected static function build(int $y, int $m, int $d): ?string
    {
        if (! checkdate($m, $d, $y) || $y < 1990 || $y > 2100) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $y, $m, $d);
    }

    /**
     * Money text -> signed minor units (paise). Handles "1,23,456.78", "₹ 1,000", "(500.00)", "500.00 Dr",
     * "500.00 Cr", "-500". Dr = money out (negative), Cr = money in (positive). Null for blank/unparsable.
     */
    public static function parseMoney($value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return (int) round($value * 100);
        }

        $s = trim((string) $value);
        if ($s === '' || $s === '-' || $s === '--') {
            return null;
        }

        $negative = false;
        if (preg_match('/^\((.*)\)$/', $s, $m)) {
            $negative = true;
            $s = $m[1];
        }
        if (preg_match('/\b(dr|debit)\.?\s*$/i', $s)) {
            $negative = true;
        }
        $s = preg_replace('/\b(dr|cr|debit|credit)\.?\s*$/i', '', $s);
        $s = str_replace(['₹', 'Rs.', 'Rs', 'INR', 'inr', ',', ' ', "\xc2\xa0"], '', $s);
        if (strpos($s, '-') === 0) {
            $negative = ! $negative;
            $s = substr($s, 1);
        } elseif (substr($s, -1) === '-') {
            $negative = ! $negative;
            $s = substr($s, 0, -1);
        }
        if (strpos($s, '+') === 0) {
            $s = substr($s, 1);
        }

        if ($s === '' || ! preg_match('/^\d*\.?\d+$|^\d+\.$/', $s)) {
            return null;
        }

        $parts = explode('.', $s, 2);
        $whole = (int) ($parts[0] === '' ? 0 : $parts[0]);
        $frac = str_pad(substr($parts[1] ?? '', 0, 3), 3, '0');
        $minor = $whole * 100 + (int) substr($frac, 0, 2) + ((int) $frac[2] >= 5 ? 1 : 0);

        return $negative ? -$minor : $minor;
    }

    /** Minor units -> "1234.50" (signed). */
    public static function formatMajor(int $minor): string
    {
        return ($minor < 0 ? '-' : '').number_format(abs($minor) / 100, 2, '.', '');
    }

    public static function cleanDescription(?string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', (string) $text));

        return mb_substr($text, 0, 1000);
    }

    /**
     * Counterparty key used for rule suggestions and learning: lower-case, reference numbers and
     * payment-rail noise removed, first three meaningful words.
     */
    public static function payeeKey(?string $description): string
    {
        $s = strtolower((string) $description);
        $s = preg_replace('/\b[a-z0-9._-]+@[a-z0-9]+\b/', ' ', $s);        // UPI handles
        $s = preg_replace('/\d{4,}/', ' ', $s);                              // long reference numbers
        $s = preg_replace('/[^a-z\s]/', ' ', $s);
        $noise = ['upi', 'neft', 'imps', 'rtgs', 'ach', 'ecs', 'nach', 'cr', 'dr', 'to', 'by', 'from', 'transfer', 'trf',
            'ref', 'no', 'txn', 'pos', 'atm', 'cash', 'payment', 'pmt', 'inb', 'mob', 'mobile', 'bank', 'ltd', 'pvt',
            'private', 'limited', 'the', 'and', 'for', 'of', 'in', 'on', 'via', 'online', 'chq', 'cheque', 'clg'];
        $noise = array_merge($noise, ['pay', 'paym', 'payme', 'paymen', 'tpt', 'ibft', 'fund', 'funds', 'remit', 'remittance', 'debit', 'credit']);
        $bankCodes = '/^(hdfc|icic|sbin|yesb|utib|kkbk|barb|ibkl|punb|cnrb|ioba|mahb|ubin|idib|fdrl|indb|bkid|canb|uboi|sibl|karb|tmbl|cbin|iobl)\w*$/';
        $words = array_values(array_filter(preg_split('/\s+/', trim($s)), function ($w) use ($noise, $bankCodes) {
            return strlen($w) > 2 && ! in_array($w, $noise, true) && ! preg_match($bankCodes, $w);
        }));

        return implode(' ', array_slice($words, 0, 3));
    }
}
