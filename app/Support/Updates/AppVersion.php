<?php

namespace Crater\Support\Updates;

use Crater\Models\Setting;

/**
 * Single source of truth for the running TUC Book version: the VERSION file that ships with the
 * code (so a deployment can never disagree with itself), falling back to the legacy `version`
 * setting.
 */
class AppVersion
{
    public const PRODUCT = 'tuc-book';

    public static function current(): string
    {
        static $fromFile = null;

        if ($fromFile === null) {
            $path = base_path('VERSION');
            $fromFile = is_file($path) ? trim((string) @file_get_contents($path)) : '';
        }

        if (self::valid($fromFile)) {
            return $fromFile;
        }

        try {
            $setting = (string) Setting::getSetting('version');
        } catch (\Throwable $e) {
            $setting = '';
        }

        return self::valid($setting) ? $setting : '0.0.0';
    }

    /** Version of the platform contract advertised to the marketplace (modules / requires). */
    public static function platform(): string
    {
        return (string) config('marketplace.platform_version', '1.0.0');
    }

    public static function valid(?string $version): bool
    {
        return (bool) preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', (string) $version);
    }

    /** Semver compare incl. pre-release (1.0.0-beta.1 < 1.0.0). Returns -1, 0 or 1. */
    public static function compare(string $a, string $b): int
    {
        $parse = function (string $v): array {
            $v = ltrim(trim($v), 'vV');
            $pre = null;
            if (str_contains($v, '+')) {
                $v = explode('+', $v, 2)[0];
            }
            if (str_contains($v, '-')) {
                [$v, $pre] = explode('-', $v, 2);
            }
            $core = array_map('intval', array_pad(explode('.', $v), 3, 0));

            return [array_slice($core, 0, 3), $pre];
        };

        [$ca, $pa] = $parse($a);
        [$cb, $pb] = $parse($b);

        for ($i = 0; $i < 3; $i++) {
            if ($ca[$i] !== $cb[$i]) {
                return $ca[$i] <=> $cb[$i];
            }
        }

        if ($pa === $pb) {
            return 0;
        }
        if ($pa === null) {
            return 1;
        }
        if ($pb === null) {
            return -1;
        }

        $ia = explode('.', $pa);
        $ib = explode('.', $pb);
        $n = max(count($ia), count($ib));
        for ($i = 0; $i < $n; $i++) {
            if (! isset($ia[$i])) {
                return -1;
            }
            if (! isset($ib[$i])) {
                return 1;
            }
            $na = ctype_digit($ia[$i]);
            $nb = ctype_digit($ib[$i]);
            if ($na && $nb) {
                if ((int) $ia[$i] !== (int) $ib[$i]) {
                    return (int) $ia[$i] <=> (int) $ib[$i];
                }
            } elseif ($na !== $nb) {
                return $na ? -1 : 1;
            } elseif ($ia[$i] !== $ib[$i]) {
                return strcmp($ia[$i], $ib[$i]) <=> 0;
            }
        }

        return 0;
    }
}
