<?php

use Crater\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Row level security, step 1: create the `tenant_isolation` policy on every tenant table (a table with a company_id column).
 * A policy on a table whose RLS is not enabled does nothing, so this migration is inert by itself.
 *
 * Postgres only (skipped on sqlite and any other driver). Switching RLS on is a separate, per-table step
 * (`php artisan rls:apply enable`), taken by this migration only when RLS_ENFORCE=true, and only for config('tenancy.rls.tables').
 * Run on the UNPOOLED host, on the Neon TEST branch first, after a backup. See docs/enterprise-platform/14-platform-security-features.md.
 */
class AddRlsCompanyPolicies extends Migration
{
    public function up()
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $exclude = config('tenancy.rls.exclude', []);
        $nullable = config('tenancy.rls.allow_null_insert', []);

        $tables = DB::select(
            'SELECT table_name FROM information_schema.columns WHERE table_schema = current_schema() AND column_name = ? ORDER BY table_name',
            ['company_id']
        );

        foreach ($tables as $row) {
            $table = $row->table_name;
            if (in_array($table, $exclude, true) || ! $this->isBaseTable($table)) {
                continue;
            }
            foreach (Rls::policyStatements($table, 'company_id', in_array($table, $nullable, true)) as $sql) {
                DB::unprepared($sql);
            }
        }

        if (config('tenancy.rls.enforce')) {
            foreach (config('tenancy.rls.tables', []) as $table) {
                if (Schema::hasTable($table)) {
                    foreach (Rls::enableStatements($table) as $sql) {
                        DB::unprepared($sql);
                    }
                }
            }
        }
    }

    public function down()
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $policies = DB::select('SELECT tablename FROM pg_policies WHERE schemaname = current_schema() AND policyname = ?', [Rls::POLICY]);

        foreach ($policies as $row) {
            foreach (Rls::disableStatements($row->tablename) as $sql) {
                DB::unprepared($sql);
            }
            foreach (Rls::dropPolicyStatements($row->tablename) as $sql) {
                DB::unprepared($sql);
            }
        }
    }

    private function isBaseTable(string $table): bool
    {
        return (bool) DB::selectOne(
            "SELECT 1 AS x FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ? AND table_type = 'BASE TABLE'",
            [$table]
        );
    }
}
