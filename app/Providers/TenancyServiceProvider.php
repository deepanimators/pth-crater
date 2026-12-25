<?php

namespace Crater\Providers;

use Crater\Database\RlsPostgresConnection;
use Illuminate\Database\Connection;
use Illuminate\Support\ServiceProvider;

/**
 * Swaps in the RLS-aware Postgres connection, only when RLS_ENFORCE=true. Off by default: nothing changes for the running system.
 */
class TenancyServiceProvider extends ServiceProvider
{
    public function register()
    {
        if (! config('tenancy.rls.enforce')) {
            return;
        }

        Connection::resolverFor('pgsql', function ($connection, $database, $prefix, $config) {
            return new RlsPostgresConnection($connection, $database, $prefix, $config);
        });
    }
}
