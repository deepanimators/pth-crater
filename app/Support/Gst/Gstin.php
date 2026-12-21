<?php

namespace Crater\Support\Gst;

/**
 * GSTIN helpers: format, mod-36 check character, state code, embedded PAN.
 * Format: 2 digit state + 10 char PAN + entity digit + 'Z' + check character.
 */
class Gstin
{
    private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    public const PATTERN = '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

    public static function normalize($gstin): ?string
    {
        $gstin = strtoupper(preg_replace('/\s+/', '', (string) $gstin));

        return $gstin === '' ? null : $gstin;
    }

    public static function checkChar(string $first14): ?string
    {
        if (strlen($first14) !== 14) {
            return null;
        }

        $sum = 0;
        for ($i = 0; $i < 14; $i++) {
            $value = strpos(self::ALPHABET, $first14[$i]);
            if ($value === false) {
                return null;
            }
            $product = $value * (($i % 2 === 0) ? 1 : 2);
            $sum += intdiv($product, 36) + ($product % 36);
        }

        return self::ALPHABET[(36 - ($sum % 36)) % 36];
    }

    /** Format + known state code + check character. */
    public static function isValid($gstin): bool
    {
        $gstin = self::normalize($gstin);

        if ($gstin === null || ! preg_match(self::PATTERN, $gstin)) {
            return false;
        }

        if (! self::knownState(substr($gstin, 0, 2))) {
            return false;
        }

        return self::checkChar(substr($gstin, 0, 14)) === $gstin[14];
    }

    public static function stateCode($gstin): ?string
    {
        $gstin = self::normalize($gstin);

        if ($gstin === null || ! preg_match('/^[0-9]{2}/', $gstin)) {
            return null;
        }

        return self::canonicalState(substr($gstin, 0, 2));
    }

    public static function pan($gstin): ?string
    {
        $gstin = self::normalize($gstin);

        return ($gstin !== null && strlen($gstin) === 15) ? substr($gstin, 2, 10) : null;
    }

    /** Legacy codes (25, 28) are mapped to the current union territory / state. */
    public static function canonicalState(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        $code = str_pad(preg_replace('/\D/', '', $code), 2, '0', STR_PAD_LEFT);

        return config('gst.legacy_state_codes.'.$code, $code);
    }

    public static function knownState(?string $code): bool
    {
        $code = $code === null ? null : str_pad(preg_replace('/\D/', '', $code), 2, '0', STR_PAD_LEFT);

        return $code !== null
            && (isset(config('gst.states')[$code]) || isset(config('gst.legacy_state_codes')[$code]));
    }

    /** State code from a free-text state name ("Tamil Nadu", "TN", "33 - Tamil Nadu"); null when unknown. */
    public static function stateCodeFromName($name): ?string
    {
        $name = strtolower(trim((string) $name));

        if ($name === '') {
            return null;
        }

        if (preg_match('/^(\d{2})\b/', $name, $m) && self::knownState($m[1])) {
            return self::canonicalState($m[1]);
        }

        $name = trim(preg_replace('/^\d{2}\s*[-:]?\s*/', '', $name));

        foreach (config('gst.states') as $code => $stateName) {
            if (strtolower($stateName) === $name) {
                return $code;
            }
        }

        return config('gst.state_aliases.'.$name);
    }
}
