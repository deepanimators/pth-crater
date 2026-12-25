<?php

namespace Tests\Unit\Generated;

use Crater\Database\RlsPostgresConnection;
use Crater\Http\Middleware\SetTenantContext;
use Crater\Http\Middleware\TenantBypass;
use Crater\Models\Unit;
use Crater\Support\Tenancy\Rls;
use Crater\Support\Tenancy\TenantContext;
use Crater\Support\Tenancy\TenantScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\SqliteTestCase;

/**
 * Tenant isolation, second wall: Eloquent tenant scope, TenantContext, RLS SQL builder, the RLS-aware Postgres connection
 * (driven through a mocked PDO) and the Postgres-only migration (must be a no-op on sqlite).
 *
 * NOT verified here (needs the Neon TEST branch): that Postgres actually enforces the policies, that pgbouncer in transaction
 * mode keeps set_config(..., true) scoped to the transaction, and the role/BYPASSRLS prerequisites. See docs/enterprise-platform/14.
 */
class TenancyTest extends SqliteTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::clear();
        config(['tenancy.scope.enabled' => false]);
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    private function units(): void
    {
        $this->row('units', ['name' => 'a1', 'company_id' => 1]);
        $this->row('units', ['name' => 'a2', 'company_id' => 1]);
        $this->row('units', ['name' => 'b1', 'company_id' => 2]);
    }

    public function test_scope_is_off_by_default_even_with_a_context(): void
    {
        $this->units();
        TenantContext::set(1);

        $this->assertSame(3, Unit::count());
    }

    public function test_scope_filters_to_the_current_company_when_enabled(): void
    {
        $this->units();
        config(['tenancy.scope.enabled' => true]);

        TenantContext::set(1);
        $this->assertSame(['a1', 'a2'], Unit::orderBy('name')->pluck('name')->all());

        TenantContext::set(2);
        $this->assertSame(['b1'], Unit::pluck('name')->all());
    }

    public function test_scope_adds_nothing_without_a_context_and_can_be_bypassed(): void
    {
        $this->units();
        config(['tenancy.scope.enabled' => true]);

        $this->assertSame(3, Unit::count(), 'cron / CLI / portal have no context');

        TenantContext::set(1);
        $this->assertSame(3, TenantContext::bypass(function () {
            return Unit::count();
        }));
        $this->assertSame(3, Unit::withoutGlobalScope(TenantScope::class)->count());
        $this->assertSame(2, Unit::count(), 'bypass is restored afterwards');
    }

    public function test_as_switches_company_temporarily_and_scope_qualifies_the_column(): void
    {
        $this->units();
        config(['tenancy.scope.enabled' => true]);
        TenantContext::set(1);

        $sql = Unit::query()->toSql();
        $this->assertStringContainsString('"units"."company_id" = ?', $sql);
        $this->assertSame(['b1'], TenantContext::as(2, function () {
            return Unit::pluck('name')->all();
        }));
        $this->assertSame(1, TenantContext::id());
    }

    public function test_context_rejects_junk_ids(): void
    {
        TenantContext::set('1; DROP TABLE x');
        $this->assertNull(TenantContext::id());
        TenantContext::set('7');
        $this->assertSame(7, TenantContext::id());
        TenantContext::set(0);
        $this->assertNull(TenantContext::id());
    }

    public function test_middleware_sets_then_clears_the_context(): void
    {
        $request = Request::create('/x');
        $request->headers->set('company', '5');
        $mw = new SetTenantContext();

        $seen = null;
        $mw->handle($request, function () use (&$seen) {
            $seen = TenantContext::id();

            return response('ok');
        });
        $this->assertSame(5, $seen);

        $mw->terminate($request, response('ok'));
        $this->assertNull(TenantContext::id());
    }

    public function test_bypass_middleware_marks_trusted_work(): void
    {
        $inside = null;
        (new TenantBypass())->handle(Request::create('/internal'), function () use (&$inside) {
            $inside = TenantContext::isBypassing();

            return response('ok');
        });

        $this->assertTrue($inside);
        $this->assertFalse(TenantContext::isBypassing());
    }

    public function test_every_model_using_the_trait_has_a_company_id_table(): void
    {
        $migrations = '';
        foreach (glob(base_path('database/migrations/*.php')) as $f) {
            $migrations .= file_get_contents($f);
        }

        $checked = 0;
        foreach (glob(base_path('app/Models/*.php')) as $file) {
            if (strpos(file_get_contents($file), 'use BelongsToTenant;') === false) {
                continue;
            }
            $class = 'Crater\\Models\\'.basename($file, '.php');
            $table = (new $class)->getTable();
            $checked++;

            $this->assertTrue(
                (bool) preg_match("/Schema::(create|table)\\('".$table."',.*?company_id/s", $migrations),
                $class.' uses BelongsToTenant but no migration gives table '.$table.' a company_id column'
            );
        }

        $this->assertGreaterThan(20, $checked);
    }

    public function test_rls_policy_sql_is_fail_closed_and_quotes_identifiers(): void
    {
        [$drop, $create] = Rls::policyStatements('accounts');

        $this->assertSame('DROP POLICY IF EXISTS tenant_isolation ON "accounts"', $drop);
        $this->assertStringContainsString("\"company_id\" = NULLIF(current_setting('app.company_id', true), '')::bigint", $create);
        $this->assertStringContainsString("current_setting('app.rls_bypass', true)", $create);
        $this->assertStringContainsString('WITH CHECK', $create);
        $this->assertStringNotContainsString('IS NULL', $create);

        $audit = Rls::policyStatements('audit_logs', 'company_id', true)[1];
        $this->assertStringContainsString('"company_id" IS NULL', substr($audit, (int) strpos($audit, 'WITH CHECK')));
        $this->assertStringNotContainsString('IS NULL', substr($audit, 0, (int) strpos($audit, 'WITH CHECK')), 'NULL rows are never readable');

        $this->assertSame(['ALTER TABLE "accounts" ENABLE ROW LEVEL SECURITY', 'ALTER TABLE "accounts" FORCE ROW LEVEL SECURITY'], Rls::enableStatements('accounts'));
        $this->assertSame('ALTER TABLE "accounts" DISABLE ROW LEVEL SECURITY', Rls::disableStatements('accounts')[1]);

        $this->expectException(\InvalidArgumentException::class);
        Rls::policyStatements('accounts; DROP TABLE users');
    }

    public function test_context_sql_is_integer_only_and_transaction_local(): void
    {
        $this->assertSame("SELECT set_config('app.company_id', '12', true), set_config('app.rls_bypass', 'off', true)", Rls::contextSql(12, false));
        $this->assertSame("SELECT set_config('app.company_id', '', true), set_config('app.rls_bypass', 'on', true)", Rls::contextSql(null, true));
        $this->assertStringContainsString("'7'", Rls::contextSql((int) '7abc', false));
    }

    /**
     * A connection over a fake PDO (plain object, not a PDO subclass: PHP 8.4 makes PDO subclasses/mocks impractical) that records
     * the order of the protocol-level calls.
     */
    private function recordingConnection(array &$log): RlsPostgresConnection
    {
        $stmt = new class {
            public function execute() { return true; }
            public function fetchAll() { return []; }
            public function setFetchMode() { return true; }
            public function bindValue() { return true; }
            public function rowCount() { return 0; }
        };

        $pdo = new class($log, $stmt) {
            private $log;
            private $stmt;

            public function __construct(array &$log, $stmt)
            {
                $this->log = &$log;
                $this->stmt = $stmt;
            }

            public function beginTransaction() { $this->log[] = 'BEGIN'; return true; }
            public function commit() { $this->log[] = 'COMMIT'; return true; }
            public function rollBack() { $this->log[] = 'ROLLBACK'; return true; }
            public function inTransaction() { return true; }
            public function exec($sql) { $this->log[] = 'EXEC '.$sql; return 0; }

            public function prepare($sql)
            {
                $this->log[] = 'PREPARE '.$sql;
                if ($sql === 'fail') {
                    throw new \PDOException('boom');
                }

                return $this->stmt;
            }
        };

        return new RlsPostgresConnection($pdo, 'db', '', []);
    }

    public function test_connection_sets_the_company_right_after_begin_inside_a_transaction(): void
    {
        $log = [];
        $conn = $this->recordingConnection($log);
        TenantContext::set(9);

        $conn->transaction(function ($c) {
            $c->statement('select 1');
        });

        $this->assertSame(['BEGIN', 'EXEC '.Rls::contextSql(9, false), 'PREPARE select 1', 'COMMIT'], $log);
    }

    public function test_connection_wraps_a_bare_query_in_its_own_short_transaction(): void
    {
        $log = [];
        $conn = $this->recordingConnection($log);
        TenantContext::set(3);

        $conn->statement('select 2');

        $this->assertSame(['BEGIN', 'EXEC '.Rls::contextSql(3, false), 'PREPARE select 2', 'COMMIT'], $log);
        $this->assertSame(0, $conn->transactionLevel(), 'nothing stays open between queries');
    }

    public function test_connection_rolls_back_the_wrapper_when_the_query_fails(): void
    {
        $log = [];
        $conn = $this->recordingConnection($log);
        TenantContext::set(3);

        try {
            $conn->statement('fail');
            $this->fail('the query should have thrown');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(['BEGIN', 'EXEC '.Rls::contextSql(3, false), 'PREPARE fail', 'ROLLBACK'], $log);
        $this->assertSame(0, $conn->transactionLevel());
    }

    public function test_connection_adds_no_overhead_without_a_tenant_and_marks_bypass(): void
    {
        $log = [];
        $conn = $this->recordingConnection($log);

        $conn->statement('select 4');
        $this->assertSame(['PREPARE select 4'], $log, 'no context: plain query, policies see no setting (fail closed)');

        $log = [];
        TenantContext::bypass(function () use ($conn) {
            $conn->statement('select 5');
        });
        $this->assertSame(['BEGIN', 'EXEC '.Rls::contextSql(null, true), 'PREPARE select 5', 'COMMIT'], $log);
    }

    public function test_savepoints_do_not_reset_the_context(): void
    {
        $log = [];
        $conn = $this->recordingConnection($log);
        TenantContext::set(4);

        $conn->transaction(function ($c) {
            $c->transaction(function ($c2) {
                $c2->statement('select 6');
            });
        });

        $this->assertSame(1, count(array_filter($log, function ($l) {
            return strpos($l, 'EXEC SELECT set_config') === 0;
        })), 'set_config only once, at the outermost BEGIN');
    }

    public function test_rls_migration_is_a_noop_on_sqlite(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());

        require_once base_path('database/migrations/2026_12_27_100000_add_rls_company_policies.php');
        $migration = new \AddRlsCompanyPolicies();
        $migration->up();
        $migration->down();

        $this->assertTrue(\Schema::hasTable('invoices'), 'nothing was touched');
    }

    public function test_rls_is_off_and_the_resolver_unchanged_by_default(): void
    {
        $this->assertFalse(config('tenancy.rls.enforce'));
        $this->assertFalse(config('tenancy.scope.enabled'));
        $this->assertNotInstanceOf(RlsPostgresConnection::class, DB::connection());
        $this->assertContains('accounts', config('tenancy.rls.tables'));
        $this->assertNotContains('users', config('tenancy.rls.tables'));
    }
}
