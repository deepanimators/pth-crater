<?php

namespace Modules\TallyImport\Support;

class TallyDecimal
{
    /**
     * "1,234.567" / "-50" / "10.00/Nos" -> minor units (x100, half-up on the third decimal), no floats.
     */
    public static function minor(string $value): int
    {
        $value = str_replace(',', '', trim($value));

        if (! preg_match('/^([+-]?)(\d*)(?:\.(\d*))?/', $value, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
            throw new ImportException("'".$value."' is not a number.");
        }

        $frac = str_pad(substr($m[3] ?? '', 0, 3), 3, '0');
        $minor = ((int) ($m[2] === '' ? '0' : $m[2])) * 100 + (int) substr($frac, 0, 2);
        if ((int) $frac[2] >= 5) {
            $minor++;
        }

        return $m[1] === '-' ? -$minor : $minor;
    }

    /** Tally dates are YYYYMMDD; ISO dates are accepted too. */
    public static function date(string $value): string
    {
        $value = trim($value);

        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $value, $m) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            if (checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return $m[1].'-'.$m[2].'-'.$m[3];
            }
        }

        throw new ImportException("'".$value."' is not a valid date (expected YYYYMMDD).");
    }
}
