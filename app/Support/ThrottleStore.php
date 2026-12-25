<?php

namespace Crater\Support;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Cache store for rate limiting and login lockout (audit F5 / P1-3). The `array` driver forgets everything
 * on every request and the `file` driver is per-instance /tmp on Vercel, so neither limits anything there.
 * Resolution: SECURITY_THROTTLE_STORE, else the default store; `array` (outside local/testing) is replaced by
 * the shared `database` store (table `cache`, migration 2026_12_26_130000, falls back to the default store if the table is missing).
 */
class ThrottleStore
{
    public static function name(): ?string
    {
        $configured = config('security.throttle_store');
        if ($configured) {
            return $configured;
        }

        $default = config('cache.default');
        if ($default === 'array' && ! app()->environment(['local', 'testing']) && self::tableExists()) {
            return 'database';
        }

        return null;
    }

    private static ?bool $tableExists = null;

    /** Never break every request because the migration has not run yet: fall back to the default store. */
    private static function tableExists(): bool
    {
        if (self::$tableExists === null) {
            try {
                self::$tableExists = Schema::hasTable('cache');
            } catch (\Throwable $e) {
                self::$tableExists = false;
            }
        }

        return self::$tableExists;
    }

    public static function cache(): Repository
    {
        return Cache::store(self::name());
    }
}
