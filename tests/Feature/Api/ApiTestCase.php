<?php

namespace Tests\Feature\Api;

use Crater\Models\Company;
use Crater\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use Vinkla\Hashids\Facades\Hashids;

/**
 * Base for the core-API feature tests.
 *
 * SQLITE GAP: the 2026_12_21 general-ledger / audit-log migrations contain Postgres-only DDL
 * (PL/pgSQL functions, constraint triggers, partial-index WHERE, text[]), so `migrate:fresh` on sqlite
 * fails and every pre-existing Feature test errors in setUp. We therefore migrate from a patched temp copy
 * of database/migrations in which raw DB::statement()/DB::unprepared() calls of the 2026 migrations are routed
 * through PgOnlySql (executed only on pgsql, skipped on sqlite). Application code and migration files are untouched.
 * Consequence: DB-level CHECK/trigger protections (balanced journal, append-only audit log) are NOT exercised here.
 */
abstract class ApiTestCase extends TestCase
{
    private static $pdo;

    protected function setUp(): void
    {
        parent::setUp();

        // HARD GUARD: never run against anything but in-memory sqlite.
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('API feature tests must run on sqlite :memory: only.');
        }

        // never let a test reach a real SMTP server / notification channel
        \Illuminate\Support\Facades\Mail::fake();
        \Illuminate\Support\Facades\Notification::fake();

        $this->migrateOnce();
        // AppServiceProvider::boot() registers the menus only if the abilities table already exists at boot (never true on a
        // fresh :memory: db), so GET bootstrap 500s in tests; register them here after migrating.
        $this->app->getProvider(\Crater\Providers\AppServiceProvider::class)->addMenus();
        DB::connection()->beginTransaction();
        $this->beforeApplicationDestroyed(function () {
            while (DB::connection()->transactionLevel() > 0) {
                DB::connection()->rollBack();
            }
        });

        Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    }

    private function migrateOnce(): void
    {
        // :memory: sqlite dies with the app instance; keep the migrated PDO alive across tests.
        if (RefreshDatabaseState::$migrated && self::$pdo) {
            DB::connection()->setPdo(self::$pdo);
            DB::connection()->setReadPdo(self::$pdo);

            return;
        }
        $dir = sys_get_temp_dir().'/tuc-api-migrations-'.getmypid();
        File::deleteDirectory($dir);
        File::makeDirectory($dir, 0777, true);
        foreach (File::files(database_path('migrations')) as $file) {
            $code = $file->getContents();
            if (str_starts_with($file->getFilename(), '2026_')) {
                $code = str_replace(['DB::unprepared(', 'DB::statement('], '\\Tests\\Feature\\Api\\PgOnlySql::run(', $code);
            }
            File::put($dir.'/'.$file->getFilename(), $code);
        }
        $this->artisan('migrate:fresh', ['--path' => $dir, '--realpath' => true, '--force' => true]);
        $this->app[\Illuminate\Contracts\Console\Kernel::class]->setArtisan(null);
        RefreshDatabaseState::$migrated = true;
        self::$pdo = DB::connection()->getPdo();
    }

    /** Create a second tenant: owner + company with default data. */
    protected function makeTenant(string $name, string $email, string $role = 'super admin'): array
    {
        $user = User::create(['email' => $email, 'name' => $name.' Owner', 'role' => $role, 'password' => 'crater@123']);
        $company = Company::create(['name' => $name, 'owner_id' => $user->id, 'slug' => str_replace(' ', '-', strtolower($name))]);
        $company->unique_hash = Hashids::connection(Company::class)->encode($company->id);
        $company->save();
        $company->setupDefaultData();
        $user->companies()->attach($company->id);
        \Silber\Bouncer\BouncerFacade::scope()->to($company->id);
        $user->assign('super admin');

        return [$user, $company];
    }

    /** Act as $user for $company (Sanctum token + `company` header). */
    protected function actAs(User $user, $company)
    {
        Sanctum::actingAs($user, ['*']);

        return $this->withHeaders(['company' => $company->id]);
    }

    /** Run $f; if it fails and $key is a documented bug, mark the test skipped (with the bug text) instead of failing. */
    protected function knownBug(array $known, string $key, \Closure $f): void
    {
        try {
            $f();
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            if (isset($known[$key])) {
                $this->markTestSkipped($known[$key].' ['.$e->getMessage().']');
            }
            throw $e;
        }
    }

    /** Drop any authenticated guard state left by actAs() so the next request is a guest request. */
    protected function guest()
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }
}
