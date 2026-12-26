<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nullable `external_ref` (string 120) + UNIQUE (company_id, external_ref) on customers, invoices, payments and
 * sales_notes (credit/debit notes). Nothing is backfilled; NULLs never collide in the unique index.
 *
 * This ALTERs existing production tables. Runbook:
 *   - take a backup first; run OFF-PEAK on the UNPOOLED host (DATABASE_URL_UNPOOLED), after terminating idle-in-transaction
 *     sessions (they would block ALTER TABLE and make the migration wait on lock_timeout);
 *   - ADD COLUMN IF NOT EXISTS (nullable, no default) is a catalog-only change; it takes a brief ACCESS EXCLUSIVE lock
 *     bounded by `lock_timeout` (5 s), so it fails fast instead of queueing behind long sessions: just re-run it;
 *   - the unique indexes are built with CREATE UNIQUE INDEX CONCURRENTLY (writes keep flowing), which cannot run inside a
 *     transaction, hence $withinTransaction = false. A failed concurrent build leaves an INVALID index: this migration drops
 *     invalid leftovers and rebuilds, so re-running is safe;
 *   - afterwards clear stale pgbouncer plans (otherwise lists fail with "cached plan must not change result type").
 */
class AddExternalRefColumns extends Migration
{
    /** CREATE INDEX CONCURRENTLY is not allowed inside a transaction block */
    public $withinTransaction = false;

    private const TABLES = [
        'customers' => 'customers_company_external_ref_unique',
        'invoices' => 'invoices_company_external_ref_unique',
        'payments' => 'payments_company_external_ref_unique',
        'sales_notes' => 'sales_notes_company_external_ref_unique',
    ];

    public function up()
    {
        $pg = DB::connection()->getDriverName() === 'pgsql';

        foreach (self::TABLES as $table => $index) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            if (! Schema::hasColumn($table, 'external_ref')) {
                if ($pg) {
                    DB::statement("SET lock_timeout = '5s'");
                    DB::statement('ALTER TABLE '.$table.' ADD COLUMN IF NOT EXISTS external_ref varchar(120) NULL');
                    DB::statement('RESET lock_timeout');
                } else {
                    Schema::table($table, function (Blueprint $t) {
                        $t->string('external_ref', 120)->nullable();
                    });
                }
            }

            if ($pg) {
                // an interrupted CONCURRENTLY build leaves an invalid index that IF NOT EXISTS would silently accept
                $invalid = DB::selectOne('select 1 as x from pg_class c join pg_index i on i.indexrelid = c.oid where c.relname = ? and not i.indisvalid', [$index]);
                if ($invalid) {
                    DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.$index);
                }
                DB::statement('CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS '.$index.' ON '.$table.' (company_id, external_ref)');
            } else {
                DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS '.$index.' ON '.$table.' (company_id, external_ref)');
            }
        }
    }

    /**
     * Drops only the indexes. The `external_ref` COLUMNS are deliberately kept: they hold the Hub's references of live
     * invoices/payments/credit notes and dropping them would silently destroy data that cannot be rebuilt. Remove a column
     * by hand only after a backup and only if you are sure no service API document uses it.
     */
    public function down()
    {
        foreach (self::TABLES as $table => $index) {
            DB::statement('DROP INDEX IF EXISTS '.$index);
        }
    }
}
