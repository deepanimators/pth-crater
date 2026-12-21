<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nullable `external_ref` (string 120) + UNIQUE (company_id, external_ref) on customers, invoices, payments and
 * sales_notes (credit/debit notes). Nothing is backfilled; NULLs never collide in the unique index.
 *
 * This ALTERs existing tables: run it on the UNPOOLED host after a backup, then clear stale pgbouncer plans
 * (otherwise lists fail with "cached plan must not change result type"). Idempotent: every step is guarded.
 */
class AddExternalRefColumns extends Migration
{
    private const TABLES = [
        'customers' => 'customers_company_external_ref_unique',
        'invoices' => 'invoices_company_external_ref_unique',
        'payments' => 'payments_company_external_ref_unique',
        'sales_notes' => 'sales_notes_company_external_ref_unique',
    ];

    public function up()
    {
        foreach (self::TABLES as $table => $index) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            if (! Schema::hasColumn($table, 'external_ref')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->string('external_ref', 120)->nullable();
                });
            }

            // IF NOT EXISTS keeps re-runs harmless (supported by PostgreSQL and SQLite)
            \DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS '.$index.' ON '.$table.' (company_id, external_ref)');
        }
    }

    public function down()
    {
        foreach (self::TABLES as $table => $index) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'external_ref')) {
                continue;
            }

            \DB::statement('DROP INDEX IF EXISTS '.$index);
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('external_ref');
            });
        }
    }
}
