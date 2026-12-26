<?php

namespace Crater\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Feature flag of the whole service API: off (default) => every /api/v1/service/* route is a plain 404.
 *
 * Also a prepared-statement self-test (once per process, cached): behind Neon's pgbouncer the 2nd prepared statement of a
 * Laravel transaction can fail with SQLSTATE 25P02 until the "disable prepares" fix is live (see docs/integrations/hub-billing.md,
 * rollout step 0). The service endpoints run many statements per transaction, so they refuse with 503 `db_unsafe_prepares`
 * instead of half-failing and leaving ledger gaps.
 */
class EnsureServiceApiEnabled
{
    /** @var bool|null cached verdict of the self-test for this PHP process */
    public static $dbSafe = null;

    /** @var int|null when a failed verdict may be re-tested (a failure is cached for 30 s only) */
    public static $retryAt = null;

    public function handle(Request $request, Closure $next)
    {
        if (! config('service_api.enabled')) {
            return response()->json(['error' => 'not_found', 'message' => 'Not found.'], 404);
        }

        if (! self::dbSafe()) {
            return response()->json(['error' => 'db_unsafe_prepares', 'message' => 'The database connection cannot run multi-statement transactions safely (prepared statements through the pooler). Service API temporarily unavailable.'], 503)
                ->header('Retry-After', '30');
        }

        return $next($request);
    }

    public static function dbSafe(): bool
    {
        if (self::$dbSafe === true || (self::$dbSafe === false && self::$retryAt !== null && time() < self::$retryAt)) {
            return self::$dbSafe;
        }

        try {
            DB::transaction(function () {
                DB::select('select 1 as a');
                DB::select('select ?::int as b', [2]);
                DB::select('select ?::boolean as c', [true]);
            });
            self::$dbSafe = true;
        } catch (\Throwable $e) {
            self::$dbSafe = false;
            self::$retryAt = time() + 30;
            Log::channel('stderr')->error('service api db self-test failed', ['error' => substr($e->getMessage(), 0, 200)]);
        }

        return self::$dbSafe;
    }
}
