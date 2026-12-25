<?php

namespace Tests\Unit\ModulesExtra\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Boots the full migration set on sqlite :memory: through PgShimConnection. Refuses to run on anything but sqlite.
 */
trait SqliteApp
{
    protected function bootSqliteSchema(): void
    {
        if (config('database.default') !== 'sqlite') {
            $this->fail('STOP: DB_CONNECTION is not sqlite');
        }
        Connection::resolverFor('sqlite', function ($connection, $database, $prefix, $config) {
            return new PgShimConnection($connection, $database, $prefix, $config);
        });
        PgShimConnection::$sharedPdo = null;
        DB::purge('sqlite');
        $this->assertInstanceOf(PgShimConnection::class, DB::connection());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        PgShimConnection::$lockAvailable = true;
        PgShimConnection::$lockAttempts = 0;
        PgShimConnection::$sharedPdo = DB::connection()->getPdo();
        Artisan::call('migrate', ['--force' => true]);
    }
}
