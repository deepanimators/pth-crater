<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * G3: tax_types.percent and taxes.percent are decimal(5,2). A 0.25% GST rate (rough diamonds) needs CGST 0.125 + SGST 0.125, which
 * decimal(5,2) stores as 0.13 + 0.13 = 0.26%. Widen both to decimal(7,3) (0.125 fits; 100.000 still fits).
 *
 * NOT RUN anywhere yet. This ALTERs existing production tables. Runbook (CLAUDE.md "Database rules"):
 *   - take a backup first (backup_neon.py -> ~/Backups/pth-crater/); never upload the dump anywhere;
 *   - run it on the UNPOOLED host (DATABASE_URL_UNPOOLED), off-peak, after terminating idle-in-transaction sessions (the owner's
 *     call: they would block the ALTER). It takes ACCESS EXCLUSIVE locks bounded by lock_timeout 5 s, so it fails fast: re-run;
 *   - changing the SCALE rewrites the table: tax_types is tiny, `taxes` holds one row per tax per document, so expect a few seconds
 *     per 100k rows. Both statements run in one transaction: all or nothing;
 *   - idempotent: a column that is already numeric with scale >= 3 and precision >= 7 (or unconstrained) is skipped; re-running is a no-op;
 *   - afterwards clear stale pgbouncer plans (otherwise lists fail with "cached plan must not change result type").
 * sqlite (tests) and any other driver: no-op, sqlite has no precision. There is no down(): narrowing would round 0.125 rates.
 */
class WidenTaxPercentColumns extends Migration
{
    private const TARGETS = ['tax_types', 'taxes'];
    public const PRECISION = 7;
    public const SCALE = 3;

    /** true when numeric(precision, scale) cannot hold decimal(7,3); an unconstrained numeric (null, null) holds anything */
    public function needsWidening(?int $precision, ?int $scale): bool
    {
        return $precision !== null && $scale !== null && ($precision < self::PRECISION || $scale < self::SCALE);
    }

    public function up()
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '5s'");

        foreach (self::TARGETS as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'percent')) {
                continue;
            }

            $col = DB::selectOne(
                'SELECT data_type, numeric_precision, numeric_scale FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?',
                [$table, 'percent']
            );
            if (! $col || $col->data_type !== 'numeric' || ! $this->needsWidening($col->numeric_precision === null ? null : (int) $col->numeric_precision, $col->numeric_scale === null ? null : (int) $col->numeric_scale)) {
                continue;
            }

            DB::statement(sprintf('ALTER TABLE "%s" ALTER COLUMN "percent" TYPE numeric(%d,%d)', $table, self::PRECISION, self::SCALE));
        }
    }

    public function down()
    {
        // intentionally empty: narrowing back to decimal(5,2) would silently round 0.125 / 0.25 rates
    }
}
