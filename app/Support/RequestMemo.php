<?php

namespace Crater\Support;

use Closure;

/**
 * Memo that lives only as long as the current application instance (one
 * request). Lets list endpoints share lookups such as settings or ownership
 * checks instead of repeating the same query for every row.
 */
class RequestMemo
{
    public static function remember(string $key, Closure $resolve)
    {
        $store = self::store();

        if (! $store->offsetExists($key)) {
            $store[$key] = $resolve();
        }

        return $store[$key];
    }

    public static function forget(string $key): void
    {
        self::store()->offsetUnset($key);
    }

    public static function put(string $key, $value): void
    {
        self::store()[$key] = $value;
    }

    public static function has(string $key): bool
    {
        return self::store()->offsetExists($key);
    }

    public static function get(string $key)
    {
        return self::store()[$key] ?? null;
    }

    protected static function store(): \ArrayObject
    {
        if (! app()->bound('request_memo')) {
            app()->instance('request_memo', new \ArrayObject());
        }

        return app('request_memo');
    }
}
