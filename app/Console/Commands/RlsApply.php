<?php

namespace Crater\Console\Commands;

use Crater\Support\Tenancy\Rls;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RlsApply extends Command
{
    protected $signature = 'rls:apply {action : status|enable|disable} {--table=* : limit to these tables (default: config tenancy.rls.tables)} {--dry-run : print the SQL only}';

    protected $description = 'Postgres RLS: show, enable or disable the tenant_isolation policy per table (staged rollout, see docs/enterprise-platform/14)';

    public function handle()
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->error('RLS is Postgres only; this connection is '.DB::connection()->getDriverName().'.');

            return 1;
        }

        $action = $this->argument('action');
        if (! in_array($action, ['status', 'enable', 'disable'], true)) {
            $this->error('action must be status, enable or disable');

            return 1;
        }

        $tables = $this->option('table') ?: config('tenancy.rls.tables', []);

        if ($action === 'status') {
            return $this->status($tables);
        }

        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                $this->warn("skip {$table}: no such table");
                continue;
            }
            if ($action === 'enable' && ! $this->policyExists($table)) {
                $this->warn("skip {$table}: policy missing, run the migration first");
                continue;
            }

            $statements = $action === 'enable' ? Rls::enableStatements($table) : Rls::disableStatements($table);
            foreach ($statements as $sql) {
                $this->line($sql);
                if (! $this->option('dry-run')) {
                    DB::unprepared($sql);
                }
            }
        }

        return 0;
    }

    private function status(array $tables): int
    {
        $rows = DB::select('SELECT c.relname AS t, c.relrowsecurity AS on_, c.relforcerowsecurity AS forced FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_schema() AND c.relkind = \'r\'');
        $state = [];
        foreach ($rows as $r) {
            $state[$r->t] = $r;
        }

        $out = [];
        foreach ($tables as $t) {
            $r = $state[$t] ?? null;
            $out[] = [$t, $r ? ($r->on_ ? 'enabled' : 'disabled') : 'missing', $r && $r->forced ? 'yes' : 'no', $r && $this->policyExists($t) ? 'yes' : 'no'];
        }
        $this->table(['table', 'RLS', 'forced', 'policy'], $out);

        $role = DB::selectOne('SELECT rolname, rolbypassrls, rolsuper FROM pg_roles WHERE rolname = current_user');
        $this->line('connected as '.$role->rolname.' (BYPASSRLS: '.($role->rolbypassrls ? 'YES, policies do NOT apply' : 'no').', superuser: '.($role->rolsuper ? 'YES' : 'no').')');
        $this->line('config: RLS_ENFORCE='.(config('tenancy.rls.enforce') ? 'true' : 'false'));

        return 0;
    }

    private function policyExists(string $table): bool
    {
        return (bool) DB::selectOne('SELECT 1 AS x FROM pg_policies WHERE schemaname = current_schema() AND tablename = ? AND policyname = ?', [$table, Rls::POLICY]);
    }
}
