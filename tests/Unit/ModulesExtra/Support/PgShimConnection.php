<?php

namespace Tests\Unit\ModulesExtra\Support;

use Closure;
use Illuminate\Database\SQLiteConnection;

/**
 * sqlite connection that tolerates the handful of Postgres-only statements used by the app, so the
 * module code paths can run on sqlite :memory: (the only database tests may use).
 *
 * SQLITE-vs-POSTGRES GAPS that this shim hides (and that therefore are NOT verified by these tests):
 *  - CHECK constraints, the deferred journal balance trigger, plpgsql functions, audit_logs immutability triggers
 *  - advisory locks / lock_timeout / statement_timeout (pg_try_advisory_xact_lock is faked as "got the lock")
 *  - jsonb / text[] column types (stored as plain text)
 *  - FOR UPDATE row locks (sqlite ignores them), regex operator, ILIKE semantics
 */
class PgShimConnection extends SQLiteConnection
{
    /** @var \PDO|null kept across DB::reconnect() so the :memory: database survives it (the app's failure paths call reconnect) */
    public static $sharedPdo = null;
    public static $lockAttempts = 0;
    public static $lockAvailable = true;

    public function __construct($pdo, $database = '', $tablePrefix = '', array $config = [])
    {
        if (self::$sharedPdo) {
            $pdo = self::$sharedPdo;
        }
        parent::__construct($pdo, $database, $tablePrefix, $config);
        // Postgres regex operator (~) emulation
        $this->getPdo()->sqliteCreateFunction('regexp', function ($pattern, $value) {
            return preg_match('/'.str_replace('/', '\\/', $pattern).'/', (string) $value) ? 1 : 0;
        }, 2);
    }

    protected function run($query, $bindings, Closure $callback)
    {
        return parent::run($this->shim($query), $bindings, $callback);
    }

    protected function shim(string $q): string
    {
        // audit chain: advisory lock probe -> constant row
        if (strpos($q, 'pg_try_advisory_xact_lock') !== false) {
            self::$lockAttempts++;

            return self::$lockAvailable ? 'SELECT ? AS a, 1 AS got' : 'SELECT ? AS a, 0 AS got';
        }
        $q = str_replace(['?::jsonb', '?::text[]', 'changed_fields::text AS changed_fields_text'], ['?', '?', 'changed_fields AS changed_fields_text'], $q);
        $q = str_replace('text[]', 'text', $q);
        $q = preg_replace("/ ~ '/", " REGEXP '", $q);
        $q = str_replace('NOW()', 'CURRENT_TIMESTAMP', $q);
        // LedgerService::nextNumber
        $q = str_replace("number ~ '^JE-[0-9]+\$'", "number GLOB 'JE-[0-9]*'", $q);
        $q = str_replace('cast(substring(number from 4) as bigint)', 'cast(substr(number, 4) as integer)', $q);

        if (preg_match('/ADD CONSTRAINT|CREATE (OR REPLACE )?FUNCTION|CREATE (CONSTRAINT )?TRIGGER|DROP TRIGGER|ALTER COLUMN .* TYPE|ALTER COLUMN .* (SET|DROP) /is', $q)) {
            return 'SELECT 1';
        }

        return $q;
    }
}
