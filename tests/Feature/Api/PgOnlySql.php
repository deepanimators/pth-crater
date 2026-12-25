<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\DB;

/** Test-only shim: runs Postgres-only raw SQL on pgsql, silently skips it on sqlite. */
class PgOnlySql
{
    public static function run(string $sql, array $bindings = [])
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            return DB::unprepared($sql);
        }

        return true;
    }
}
