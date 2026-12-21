<?php

namespace Crater\Support\Gst;

use Illuminate\Support\Facades\Schema;

/**
 * The GST columns are added by migration 2026_12_26_100000. Code ships before the migration is run on production
 * (deploys are decoupled from DDL), so every write path asks here first and silently skips columns that do not exist yet.
 */
class GstSchema
{
    /** @var array<string,bool> */
    private static $cache = [];

    public static function has(string $table, string $column): bool
    {
        $key = $table.'.'.$column;

        if (! array_key_exists($key, self::$cache)) {
            try {
                self::$cache[$key] = Schema::hasColumn($table, $column);
            } catch (\Throwable $e) {
                self::$cache[$key] = false;
            }
        }

        return self::$cache[$key];
    }

    /** Keep only the keys of $data that are real columns of $table (for the GST columns listed in $gstColumns). */
    public static function only(string $table, array $data, array $gstColumns): array
    {
        foreach ($gstColumns as $column) {
            if (array_key_exists($column, $data) && ! self::has($table, $column)) {
                unset($data[$column]);
            }
        }

        return $data;
    }

    public static function flush(): void
    {
        self::$cache = [];
    }
}
