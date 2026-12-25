<?php

namespace Tests\Unit\ModulesExtra\Support;

use Crater\Models\Company;
use Crater\Models\User;
use Crater\Support\Modules\EntitlementService;
use Crater\Support\Modules\MarketplaceClient;
use Crater\Support\Modules\MarketplaceSettings;
use Crater\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Silber\Bouncer\BouncerFacade;
use Tests\TestCase;
use Vinkla\Hashids\Facades\Hashids;

/**
 * Two-tenant fixture on sqlite :memory: (see PgShimConnection for the Postgres gaps).
 *   company 1 = seeded "xyz", owner = user 1 (grandfathered)
 *   company 2 = "tenant-b", owner = user B
 * Grandfathered ids default to [1] here so company 2 is an UNLICENSED company unless a test grants it.
 */
abstract class PlatformTestCase extends TestCase
{
    use SqliteApp;

    protected $userA;
    protected $userB;
    protected $companyA;
    protected $companyB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootSqliteSchema();
        config(['marketplace.grandfathered_company_ids' => [1], 'marketplace.allow_local_grants' => false, 'security.mfa.enabled' => false]);
        Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);

        $this->userA = User::find(1);
        $this->companyA = Company::find(1);
        $this->userB = User::create(['email' => 'b-owner@example.com', 'name' => 'B Owner', 'role' => 'super admin', 'password' => 'Str0ng-pass-123']);
        $this->companyB = $this->makeCompany('Tenant B', 'tenant-b', $this->userB);
        // menus are registered at boot only when the app is "installed"; do it now that the schema exists
        (new \Crater\Providers\AppServiceProvider($this->app))->addMenus();
        \Crater\Services\Audit\AuditService::drain(true);
        \DB::table('audit_logs')->delete(); // fixture noise; tests start with an empty trail
        $this->resetModules();
    }

    protected function makeCompany(string $name, string $slug, User $owner): Company
    {
        $c = Company::create(['name' => $name, 'owner_id' => $owner->id, 'slug' => $slug]);
        $c->unique_hash = Hashids::connection(Company::class)->encode($c->id);
        $c->save();
        $c->setupDefaultData();
        $owner->companies()->attach($c->id);
        BouncerFacade::scope()->to($c->id);
        $owner->assign('super admin');

        return $c;
    }

    /** non-owner member of $company (role "user", no abilities) */
    protected function makeMember(Company $company, string $email = 'member@example.com'): User
    {
        $u = User::create(['email' => $email, 'name' => 'Member', 'role' => 'user', 'password' => 'Str0ng-pass-123']);
        $u->companies()->attach($company->id);

        return $u;
    }

    /** forget memoised licence state (a real request gets a fresh container) */
    protected function resetModules(): void
    {
        $this->app->forgetInstance(MarketplaceSettings::class);
        $this->app->forgetInstance(EntitlementService::class);
        $this->app->forgetInstance(MarketplaceClient::class);
        $this->app->forgetInstance(ModuleRegistry::class);
        if ($this->app->bound('request_memo')) {
            $this->app->forgetInstance('request_memo');
        }
        \Crater\Services\Accounting\AccountResolver::flush();
        BouncerFacade::refresh();
    }

    protected function grandfather(array $ids): void
    {
        config(['marketplace.grandfathered_company_ids' => $ids]);
        $this->resetModules();
    }

    protected function actingAsUser(User $user, $companyId = null, array $headers = []): self
    {
        $this->resetModules();
        Sanctum::actingAs($user, ['*']);
        $h = $headers;
        if ($companyId !== null) {
            $h['company'] = (string) $companyId;
        }

        return $this->withHeaders($h);
    }

    protected function apiAs(User $user, $companyId, string $method, string $uri, array $data = [], array $headers = [])
    {
        $this->actingAsUser($user, $companyId, $headers);

        return $this->json($method, $uri, $data);
    }

    protected function markInstalled(bool $completed = true): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('database_created', 'database_created');
        \Crater\Models\Setting::setSetting('profile_complete', $completed ? 'COMPLETED' : 4);
    }
}
