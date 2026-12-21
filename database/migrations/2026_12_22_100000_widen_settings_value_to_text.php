<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * settings.value was varchar(255). The encrypted marketplace licence token (an RS256 JWT, ~1-2 KB after
 * encryption) does not fit, so connecting the installation (or `modules:test-licence --store`) failed with
 * "value too long for type character varying(255)". company_settings.value is already text.
 *
 * NOTE (Neon + pgbouncer): this changes the result type of `select * from settings`; after running it
 * on a pooled database, reset idle pooled connections or the app may answer
 * "cached plan must not change result type" until they recycle.
 */
class WidenSettingsValueToText extends Migration
{
    public function up()
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE settings ALTER COLUMN value TYPE text');
        } elseif (DB::connection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE settings MODIFY value TEXT NULL');
        }
    }

    public function down()
    {
        // intentionally empty: shrinking the column could truncate stored licences
    }
}
