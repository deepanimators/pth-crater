<?php

namespace Tests\Unit\Modules;

use Crater\Models\CompanyModule;
use Crater\Support\Modules\EntitlementService;
use Crater\Support\Modules\LicenceException;
use Crater\Support\Modules\LicenseVerifier;
use Crater\Support\Modules\MarketplaceClient;
use Crater\Support\Modules\MarketplaceSettings;
use Crater\Support\Modules\ModuleGate;
use Crater\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Module kernel: licence verification matrix, manifest registry, entitlement/gate truth table,
 * middleware responses, marketplace client + refresh. Runs on sqlite :memory: with a throwaway
 * RSA key — never touches a real database or the real marketplace (Http is faked).
 */
class ModuleKernelTest extends TestCase
{
    protected $key;
    protected $pem;
    protected $iid = '3f1c2d5e-9a47-4c0b-8e51-7b2c0d9f1a66';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'), 'tests must run on sqlite');

        $this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->pem = openssl_pkey_get_details($this->key)['key'];

        config([
            'marketplace.keys' => ['test-kid' => ['alg' => 'RS256', 'pem' => $this->pem]],
            'marketplace.issuer' => 'https://tucnow.in',
            'marketplace.audience' => 'tucbook-installation',
            'marketplace.url' => 'https://tucnow.in',
            'marketplace.grandfathered_company_ids' => [1, 2],
            'marketplace.allow_local_grants' => false,
        ]);

        Schema::create('settings', function ($t) {
            $t->id();
            $t->string('option');
            $t->text('value')->nullable();
            $t->timestamps();
        });
        Schema::create('companies', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('slug')->nullable();
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->timestamps();
        });
        (include_once base_path('database/migrations/2026_12_22_000000_create_module_kernel_tables.php')) ;
        (new \CreateModuleKernelTables())->up();

        $this->app->forgetInstance(MarketplaceSettings::class);
        $this->app->forgetInstance(EntitlementService::class);
        $this->app->forgetInstance(MarketplaceClient::class);
        $this->app->forgetInstance(LicenseVerifier::class);
        $this->app->forgetInstance(ModuleRegistry::class);
    }

    // -- helpers ---------------------------------------------------------------------------------

    protected function token(array $override = [], ?string $kid = 'test-kid', ?array $header = null, $key = null): string
    {
        $now = time();
        $claims = array_merge([
            'iss' => 'https://tucnow.in', 'aud' => 'tucbook-installation', 'sub' => $this->iid, 'jti' => 'lic_'.uniqid(),
            'iat' => $now - 60, 'nbf' => $now - 60, 'exp' => $now + 7 * 86400, 'refresh_after' => $now + 21600,
            'grace_days' => 14, 'ver' => 1, 'acct' => 'acct_1', 'dom' => 'x', 'tier' => 'pro',
            'ent' => [['m' => 'accounting', 'st' => 'active', 'plan' => 'pro', 'src' => 'marketplace', 'exp' => $now + 365 * 86400, 'cmp' => ['*'], 'lim' => ['companies' => 2]]],
            'rev' => [],
        ], $override);

        $header = $header ?? ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $kid];
        $h = LicenseVerifier::b64uEncode(json_encode($header));
        $p = LicenseVerifier::b64uEncode(json_encode($claims));
        openssl_sign("$h.$p", $sig, $key ?? $this->key, OPENSSL_ALGO_SHA256);

        return "$h.$p.".LicenseVerifier::b64uEncode($sig);
    }

    protected function connectWith(string $jwt): EntitlementService
    {
        $settings = app(MarketplaceSettings::class);
        $settings->set('marketplace_installation_id', $this->iid);
        $settings->setInstallToken(str_repeat('t', 24));
        $settings->set('marketplace_license_token', $jwt);

        $service = app(EntitlementService::class);
        $service->forgetMemo();

        return $service;
    }

    protected function enable(int $company, string $slug, bool $on = true): void
    {
        CompanyModule::updateOrCreate(['company_id' => $company, 'slug' => $slug], ['enabled' => $on]);
        app(EntitlementService::class)->forgetMemo();
    }

    // -- LicenseVerifier -------------------------------------------------------------------------

    public function test_verifier_accepts_valid_token_and_rejects_tampering()
    {
        $v = new LicenseVerifier(config('marketplace.keys'), 'https://tucnow.in', 'tucbook-installation', 300);
        $jwt = $this->token();

        $claims = $v->verify($jwt, $this->iid);
        $this->assertSame('test-kid', $claims['_kid']);
        $this->assertSame($this->iid, $claims['sub']);

        // payload tampered
        [$h, $p, $s] = explode('.', $jwt);
        $evil = json_decode(LicenseVerifier::b64uDecode($p), true);
        $evil['ent'][0]['lim']['companies'] = 999;
        $tampered = $h.'.'.LicenseVerifier::b64uEncode(json_encode($evil)).'.'.$s;
        $this->assertReason('bad_signature', function () use ($v, $tampered) {
            $v->verify($tampered, $this->iid);
        });
    }

    public function test_verifier_rejection_matrix()
    {
        $v = new LicenseVerifier(config('marketplace.keys'), 'https://tucnow.in', 'tucbook-installation', 300);
        $now = time();

        $this->assertReason('malformed', function () use ($v) {
            $v->verify('abc.def', $this->iid);
        });
        $this->assertReason('unknown_kid', function () use ($v) {
            $v->verify($this->token([], 'nope'), $this->iid);
        });
        $this->assertReason('alg_mismatch', function () use ($v) {
            $v->verify($this->token([], null, ['alg' => 'none', 'typ' => 'JWT', 'kid' => 'test-kid']), $this->iid);
        });
        $this->assertReason('alg_mismatch', function () use ($v) {
            $v->verify($this->token([], null, ['alg' => 'HS256', 'typ' => 'JWT', 'kid' => 'test-kid']), $this->iid);
        });
        $this->assertReason('bad_issuer', function () use ($v) {
            $v->verify($this->token(['iss' => 'https://evil.example']), $this->iid);
        });
        $this->assertReason('bad_audience', function () use ($v) {
            $v->verify($this->token(['aud' => 'svc:ai-assistant']), $this->iid);
        });
        $this->assertReason('bad_subject', function () use ($v) {
            $v->verify($this->token(['sub' => 'another-installation']), $this->iid);
        });
        $this->assertReason('not_yet_valid', function () use ($v, $now) {
            $v->verify($this->token(['nbf' => $now + 3600, 'iat' => $now]), $this->iid);
        });
        $this->assertReason('missing_ent', function () use ($v) {
            $claims = ['ent' => null];
            $v->verify($this->token($claims), $this->iid);
        });

        // signed with a different key
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertReason('bad_signature', function () use ($v, $other) {
            $v->verify($this->token([], 'test-kid', null, $other), $this->iid);
        });

        // clock skew: nbf 2 minutes in the future is tolerated (±300 s)
        $this->assertIsArray($v->verify($this->token(['nbf' => $now + 120, 'iat' => $now + 120]), $this->iid));
    }

    public function test_phase_active_grace_expired()
    {
        $v = new LicenseVerifier(config('marketplace.keys'), 'https://tucnow.in', 'tucbook-installation', 300);
        $now = 1800000000;
        $claims = ['exp' => $now, 'grace_days' => 14];

        $this->assertSame('active', $v->phase($claims, $now - 10));
        $this->assertSame('active', $v->phase($claims, $now + 200));           // inside skew
        $this->assertSame('grace', $v->phase($claims, $now + 3600));
        $this->assertSame('grace', $v->phase($claims, $now + 14 * 86400));
        $this->assertSame('expired', $v->phase($claims, $now + 14 * 86400 + 60));
        $this->assertSame($now + 14 * 86400, $v->graceUntil($claims));
    }

    // -- ModuleRegistry --------------------------------------------------------------------------

    public function test_registry_reads_bundled_manifests_in_dependency_order()
    {
        $registry = new ModuleRegistry();
        $slugs = array_keys($registry->all());

        $this->assertEmpty($registry->errors());
        foreach (['accounting', 'banking', 'purchases', 'audit-log', 'ai-assistant', 'inventory'] as $slug) {
            $this->assertContains($slug, $slugs);
        }
        $this->assertLessThan(array_search('banking', $slugs), array_search('accounting', $slugs));
        $this->assertSame(['accounting'], $registry->get('banking')['depends_on']);
        $this->assertEmpty(
            array_diff(['banking', 'purchases', 'inventory', 'tally-import', 'payment-links', 'approvals'], $registry->dependentsOf('accounting')),
            'every module that depends on accounting is listed'
        );
    }

    public function test_registry_rejects_bad_manifests_cycles_and_missing_dependencies()
    {
        $dir = sys_get_temp_dir().'/mods_'.uniqid();
        $make = function ($name, $manifest) use ($dir) {
            mkdir("$dir/$name", 0777, true);
            file_put_contents("$dir/$name/module.json", is_string($manifest) ? $manifest : json_encode($manifest));
        };
        $ok = function ($slug, $deps = [], $extra = []) {
            return ['name' => ucfirst($slug), 'slug' => $slug, 'version' => '1.0.0', 'tucbook' => array_merge(['depends_on' => $deps, 'requires_platform' => '^1.0'], $extra)];
        };

        $make('A', $ok('alpha', ['beta']));
        $make('B', $ok('beta', ['alpha']));          // cycle
        $make('C', $ok('gamma', ['missing']));        // missing dep
        $make('D', $ok('delta'));                     // fine
        $make('E', ['name' => 'E', 'slug' => 'Bad Slug', 'version' => '1.0.0']);
        $make('F', $ok('future', [], ['requires_platform' => '^9.0']));
        $make('G', '{not json');

        $registry = new ModuleRegistry($dir);
        $this->assertSame(['delta'], array_keys($registry->all()));

        $errors = array_column($registry->errors(), 'error');
        $this->assertContains('dependency_cycle', $errors);
        $this->assertContains('missing_dependency:missing', $errors);
        $this->assertContains('invalid_slug', $errors);
        $this->assertContains('platform_version_unsupported', $errors);
        $this->assertContains('invalid_json', $errors);
    }

    public function test_semver_constraints()
    {
        $this->assertTrue(ModuleRegistry::satisfies('1.4.2', '^1.0'));
        $this->assertFalse(ModuleRegistry::satisfies('2.0.0', '^1.0'));
        $this->assertTrue(ModuleRegistry::satisfies('1.2.9', '~1.2'));
        $this->assertFalse(ModuleRegistry::satisfies('1.3.0', '~1.2.0'));
        $this->assertTrue(ModuleRegistry::satisfies('1.0.0', '>=1.0.0 <2.0.0'));
        $this->assertTrue(ModuleRegistry::satisfies('0.3.4', '^0.3'));
        $this->assertFalse(ModuleRegistry::satisfies('0.4.0', '^0.3'));
        $this->assertTrue(ModuleRegistry::satisfies('9.9.9', '*'));
    }

    // -- EntitlementService / gate truth table -----------------------------------------------------

    public function test_grandfathered_companies_work_without_any_marketplace_connection()
    {
        $s = app(EntitlementService::class)->state('accounting', 1);

        $this->assertTrue($s['allowed']);
        $this->assertTrue($s['writable']);
        $this->assertSame('grandfathered', $s['source']);
        $this->assertTrue(ModuleGate::allows('banking', 2, true));

        // …but owners can still switch a module off for a grandfathered company
        $this->enable(1, 'purchases', false);
        $this->assertFalse(ModuleGate::allows('purchases', 1));
        $this->assertSame('disabled', app(EntitlementService::class)->state('purchases', 1)['status']);
    }

    public function test_new_company_without_licence_is_locked()
    {
        $s = app(EntitlementService::class)->state('accounting', 3);

        $this->assertFalse($s['allowed']);
        $this->assertSame('not_entitled', $s['reason']);
        $this->assertSame('locked', $s['status']);
    }

    public function test_entitled_but_not_enabled_then_enabled()
    {
        $service = $this->connectWith($this->token());

        $s = $service->state('accounting', 3);
        $this->assertTrue($s['entitled']);
        $this->assertFalse($s['enabled']);
        $this->assertSame('not_enabled', $s['reason']);
        $this->assertFalse($s['allowed']);

        $this->enable(3, 'accounting');
        $s = $service->state('accounting', 3);
        $this->assertTrue($s['allowed'] && $s['writable']);
        $this->assertSame('active', $s['status']);
        $this->assertSame(['companies' => 2], $s['limits']);
    }

    public function test_dependencies_must_be_active()
    {
        $now = time();
        $service = $this->connectWith($this->token(['ent' => [
            ['m' => 'banking', 'st' => 'active', 'plan' => 'pro', 'src' => 'marketplace', 'exp' => $now + 86400 * 90, 'cmp' => ['*'], 'lim' => []],
        ]]));

        $this->enable(3, 'banking');
        $s = $service->state('banking', 3);
        $this->assertFalse($s['allowed']);
        $this->assertSame('dependency_missing', $s['reason']);
    }

    public function test_company_binding_by_opaque_handle()
    {
        $now = time();
        $svc = app(EntitlementService::class);
        app(MarketplaceSettings::class)->set('marketplace_installation_id', $this->iid);
        $handle = $svc->companyHandle(3);

        $service = $this->connectWith($this->token(['ent' => [
            ['m' => 'accounting', 'st' => 'active', 'plan' => 'pro', 'src' => 'marketplace', 'exp' => $now + 86400 * 90, 'cmp' => [$handle], 'lim' => []],
        ]]));
        $this->enable(3, 'accounting');
        $this->enable(4, 'accounting');

        $this->assertTrue($service->state('accounting', 3)['allowed']);
        $this->assertFalse($service->state('accounting', 4)['allowed']);
        $this->assertSame('not_entitled', $service->state('accounting', 4)['reason']);
    }

    public function test_grace_then_read_only_after_expiry()
    {
        $now = time();
        $ent = function ($exp) use ($now) {
            return [['m' => 'accounting', 'st' => 'active', 'plan' => 'pro', 'src' => 'marketplace', 'exp' => $exp, 'cmp' => ['*'], 'lim' => []]];
        };

        // subscription ended 3 days ago, token itself still valid → grace (full function + banner)
        $service = $this->connectWith($this->token(['ent' => $ent($now - 3 * 86400)]));
        $this->enable(3, 'accounting');
        $s = $service->state('accounting', 3);
        $this->assertSame('grace', $s['status']);
        $this->assertTrue($s['writable']);
        $this->assertNotNull($s['grace_until']);

        // 30 days past expiry → expired, read-only
        $service = $this->connectWith($this->token(['ent' => $ent($now - 30 * 86400)]));
        $s = $service->state('accounting', 3);
        $this->assertSame('expired', $s['status']);
        $this->assertTrue($s['allowed']);
        $this->assertFalse($s['writable']);
        $this->assertTrue($s['read_only']);

        // trial status
        $service = $this->connectWith($this->token(['ent' => [['m' => 'accounting', 'st' => 'trial', 'plan' => 'starter', 'src' => 'marketplace', 'exp' => $now + 5 * 86400, 'cmp' => ['*'], 'lim' => []]]]));
        $this->assertSame('trial', $service->state('accounting', 3)['status']);

        // suspended
        $service = $this->connectWith($this->token(['ent' => [['m' => 'accounting', 'st' => 'suspended', 'plan' => 'pro', 'src' => 'marketplace', 'exp' => $now + 86400, 'cmp' => ['*'], 'lim' => []]]]));
        $s = $service->state('accounting', 3);
        $this->assertSame('suspended', $s['status']);
        $this->assertFalse($s['allowed']);
    }

    public function test_token_expired_beyond_grace_means_expired_even_for_open_ended_entitlements()
    {
        $now = time();
        $service = $this->connectWith($this->token(['exp' => $now - 30 * 86400, 'iat' => $now - 40 * 86400, 'nbf' => $now - 40 * 86400, 'ent' => [
            ['m' => 'accounting', 'st' => 'active', 'plan' => 'pro', 'src' => 'marketplace', 'exp' => null, 'cmp' => ['*'], 'lim' => []],
            ['m' => 'audit-log', 'st' => 'active', 'plan' => 'pro', 'src' => 'grandfathered', 'exp' => null, 'cmp' => ['*'], 'lim' => []],
        ]]));
        $this->enable(3, 'accounting');
        $this->enable(3, 'audit-log');

        $this->assertSame('expired', $service->state('accounting', 3)['status']);       // stale token
        $this->assertSame('active', $service->state('audit-log', 3)['status']);          // perpetual grandfathered
    }

    public function test_db_edits_cannot_unlock_modules_and_manual_grants_need_the_flag()
    {
        $service = $this->connectWith($this->token(['ent' => []]));
        \Crater\Models\ModuleLicense::create(['slug' => 'accounting', 'status' => 'active', 'source' => 'marketplace']);
        $this->enable(3, 'accounting');
        $service->forgetMemo();
        $this->assertFalse($service->state('accounting', 3)['allowed'], 'a forged marketplace row must not unlock');

        \Crater\Models\ModuleLicense::where('slug', 'accounting')->update(['source' => 'manual']);
        $service->forgetMemo();
        $this->assertFalse($service->state('accounting', 3)['allowed'], 'manual grants are ignored unless allowed');

        config(['marketplace.allow_local_grants' => true]);
        $service->forgetMemo();
        $this->assertTrue($service->state('accounting', 3)['allowed']);
    }

    public function test_revoked_token_is_ignored_and_tampered_stored_token_is_rejected()
    {
        $jwt = $this->token(['jti' => 'lic_revoke_me']);
        $service = $this->connectWith($jwt);
        $this->enable(3, 'accounting');
        $this->assertTrue($service->state('accounting', 3)['allowed']);

        app(MarketplaceSettings::class)->addRevokedJti(['lic_revoke_me']);
        $service->forgetMemo();
        $this->assertFalse($service->state('accounting', 3)['allowed']);

        // someone edits the stored token in the DB
        [$h, $p, $s] = explode('.', $this->token());
        $forged = $h.'.'.LicenseVerifier::b64uEncode(json_encode(['iss' => 'https://tucnow.in'])).'.'.$s;
        $service = $this->connectWith($forged);
        $this->assertFalse($service->state('accounting', 3)['allowed']);
    }

    // -- middleware ------------------------------------------------------------------------------

    public function test_middleware_responses()
    {
        Route::middleware('module:accounting')->group(function () {
            Route::get('/_modtest/read', function () {
                return 'ok';
            });
            Route::post('/_modtest/write', function () {
                return 'ok';
            });
            Route::get('/_modtest/export', function () {
                return 'csv';
            });
        });

        // not licensed → 402
        $r = $this->withHeaders(['company' => '3'])->getJson('/_modtest/read');
        $r->assertStatus(402)->assertJson(['error' => 'module_not_licensed', 'module' => 'accounting', 'reason' => 'not_entitled']);
        $this->assertNotEmpty($r->json('buy_url'));
        $this->assertSame('/admin/modules/accounting', $r->json('manage_url'));

        // locked modules still allow data export
        $this->withHeaders(['company' => '3'])->getJson('/_modtest/export')->assertOk();

        // grandfathered → ok
        $this->withHeaders(['company' => '1'])->getJson('/_modtest/read')->assertOk();
        $this->withHeaders(['company' => '1'])->postJson('/_modtest/write')->assertOk();

        // licensed but switched off → 403 module_disabled
        $this->connectWith($this->token());
        $this->withHeaders(['company' => '3'])->getJson('/_modtest/read')->assertStatus(403)->assertJson(['error' => 'module_disabled']);

        // enabled → ok, and write works
        $this->enable(3, 'accounting');
        $this->withHeaders(['company' => '3'])->postJson('/_modtest/write')->assertOk();

        // expired → reads pass, writes 402 module_read_only
        $this->connectWith($this->token(['ent' => [['m' => 'accounting', 'st' => 'active', 'plan' => 'pro', 'src' => 'marketplace', 'exp' => time() - 60 * 86400, 'cmp' => ['*'], 'lim' => []]]]));
        $this->withHeaders(['company' => '3'])->getJson('/_modtest/read')->assertOk();
        $this->withHeaders(['company' => '3'])->postJson('/_modtest/write')->assertStatus(402)->assertJson(['error' => 'module_read_only']);

        // grace period → ok with banner header
        $this->connectWith($this->token(['ent' => [['m' => 'accounting', 'st' => 'active', 'plan' => 'pro', 'src' => 'marketplace', 'exp' => time() - 2 * 86400, 'cmp' => ['*'], 'lim' => []]]]));
        $this->withHeaders(['company' => '3'])->getJson('/_modtest/read')->assertOk()->assertHeader('X-Module-Grace-Until');
    }

    // -- marketplace client + refresh/connect --------------------------------------------------------

    public function test_client_refuses_unsafe_targets()
    {
        $client = app(MarketplaceClient::class);
        $this->assertNull($client->validateTarget());

        foreach (['http://tucnow.in' => 'marketplace_requires_https', 'https://127.0.0.1' => 'marketplace_host_not_allowed',
            'https://10.0.0.5' => 'marketplace_host_not_allowed', 'https://localhost' => 'marketplace_host_not_allowed', 'ftp://x' => 'invalid_marketplace_url'] as $url => $expected) {
            config(['marketplace.url' => $url]);
            $this->assertSame($expected, (new MarketplaceClient(app(MarketplaceSettings::class)))->validateTarget(), $url);
        }
    }

    public function test_connect_refresh_stores_verified_token_and_rows()
    {
        $now = time();
        $jwt = $this->token(['ver' => 5]);

        Http::fake([
            'tucnow.in/api/v1/ping' => Http::response(['ok' => true, 'account' => ['id' => 'acct_1', 'name' => 'TUC Now Solutions']], 200),
            'tucnow.in/api/v1/installations/register' => Http::response(['installation_id' => 'x', 'install_secret' => 'sekret', 'status' => 'active'], 201),
            'tucnow.in/api/v1/entitlements*' => Http::response(['token' => $jwt, 'expires_at' => date('c', $now + 86400), 'entitlement_version' => 5, 'revocations' => []], 200),
        ]);

        // the platform generates its own installation id; the fake token's `sub` must match it
        app(MarketplaceSettings::class)->set('marketplace_installation_id', $this->iid);

        $service = app(EntitlementService::class);
        $result = $service->connect(str_repeat('a', 32));

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertTrue($service->connected());
        $this->assertSame(5, app(MarketplaceSettings::class)->licenseVersion());
        $this->assertSame('acct_1', $service->summary()['account']['id']);
        $this->assertDatabaseHas('module_licenses', ['slug' => 'accounting', 'status' => 'active', 'source' => 'marketplace']);
        $this->assertDatabaseHas('licence_events', ['type' => 'refresh_ok']);

        // the install token is stored encrypted
        $this->assertNotSame(str_repeat('a', 32), \Crater\Models\Setting::getSetting('marketplace_install_token'));
        $this->assertSame(str_repeat('a', 32), app(MarketplaceSettings::class)->installToken());

        // requests carry the bearer token, installation id and a signature
        Http::assertSent(function ($request) {
            return $request->url() === 'https://tucnow.in/api/v1/entitlements?installation_id='.$this->iid.'&companies='
                || (strpos($request->url(), '/api/v1/entitlements') !== false
                    && $request->hasHeader('Authorization', 'Bearer '.str_repeat('a', 32))
                    && $request->hasHeader('X-Installation-Id', $this->iid)
                    && $request->hasHeader('X-Signature'));
        });

        // rollback protection: an older entitlement_version is rejected
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['tucnow.in/api/v1/entitlements*' => Http::response(['token' => $this->token(['ver' => 2]), 'entitlement_version' => 2], 200)]);
        $result = $service->refresh(true);
        $this->assertFalse($result['ok']);
        $this->assertSame('rollback_rejected', $result['error']);
        $this->assertSame(5, app(MarketplaceSettings::class)->licenseVersion());
    }

    public function test_connect_with_invalid_token_stores_nothing_and_refresh_failure_keeps_old_licence()
    {
        Http::fake(['tucnow.in/api/v1/ping' => Http::response(['error' => ['code' => 'invalid_token', 'message' => 'no', 'status' => 401]], 401)]);

        $service = app(EntitlementService::class);
        $result = $service->connect(str_repeat('b', 32));

        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_token', $result['error']);
        $this->assertFalse($service->connected());

        // offline: refresh fails but the stored licence keeps working (grace)
        $service = $this->connectWith($this->token());
        $this->enable(3, 'accounting');
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['tucnow.in/*' => Http::response('boom', 500)]);
        $result = $service->refresh(true);
        $this->assertFalse($result['ok']);
        $this->assertTrue($service->state('accounting', 3)['allowed']);
        $this->assertDatabaseHas('licence_events', ['type' => 'refresh_fail']);
    }

    public function test_redirects_are_not_followed_and_unreachable_marketplace_is_not_fatal()
    {
        Http::fake(['tucnow.in/api/v1/ping' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data'])]);

        $ping = app(MarketplaceClient::class)->ping(str_repeat('c', 24));
        $this->assertFalse($ping['ok']);
        Http::assertSentCount(1); // no follow-up request to the redirect target

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('timeout');
        });
        $ping = app(MarketplaceClient::class)->ping(str_repeat('c', 24));
        $this->assertFalse($ping['ok']);
        $this->assertSame('network_error', $ping['error']);
    }

    // -- catalogue + controllers -------------------------------------------------------------------

    public function test_catalogue_never_fails_without_or_with_a_broken_marketplace()
    {
        $catalogue = app(\Crater\Support\Modules\ModuleCatalogue::class);

        $out = $catalogue->list(3);
        $this->assertFalse($out['meta']['connected']);
        $this->assertCount(count(glob(base_path('Modules').'/*/module.json')), $out['data']);   // every bundled module is listed
        $accounting = collect($out['data'])->firstWhere('slug', 'accounting');
        $this->assertSame('locked', $accounting['status']);
        $this->assertTrue($accounting['bundled']);
        $this->assertSame('Accounting', $accounting['module_name']);
        $this->assertFalse($accounting['purchased']);
        $this->assertStringContainsString('tucnow.in/catalog/accounting', $accounting['buy_url']);

        // connected but the marketplace answers 500 → still the local list, with the error in meta
        $this->connectWith($this->token());
        Http::fake(['tucnow.in/*' => Http::response('boom', 500)]);
        $out = app(\Crater\Support\Modules\ModuleCatalogue::class)->list(3);
        $this->assertTrue($out['meta']['connected']);
        $this->assertNotNull($out['meta']['error']);
        $this->assertCount(count(glob(base_path('Modules').'/*/module.json')), $out['data']);   // every bundled module is listed

        // connected and healthy → remote data merged (prices in major units, remote-only modules listed)
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['tucnow.in/api/v1/modules*' => Http::response(['data' => [
            ['slug' => 'accounting', 'name' => 'Accounting', 'latest_version' => '1.2.0', 'cover' => 'https://x/c.png',
                'plans' => [['code' => 'starter', 'interval' => 'month', 'price' => ['INR' => 49900]], ['code' => 'pro', 'interval' => 'year', 'price' => ['INR' => 499000]]]],
            ['slug' => 'whatsapp', 'name' => 'WhatsApp', 'latest_version' => '0.1.0'],
        ], 'meta' => ['bundles' => [['slug' => 'tuc-book-pro']]]], 200)]);
        $out = app(\Crater\Support\Modules\ModuleCatalogue::class)->list(3);
        $accounting = collect($out['data'])->firstWhere('slug', 'accounting');
        $this->assertEquals(499, $accounting['monthly_price']);
        $this->assertEquals(4990, $accounting['yearly_price']);
        $this->assertTrue($accounting['purchased']);
        $this->assertTrue($accounting['update_available']);
        $whatsapp = collect($out['data'])->firstWhere('slug', 'whatsapp');
        $this->assertFalse($whatsapp['installed']);
        $this->assertSame('not_installed', $whatsapp['status']);
        $this->assertSame('tuc-book-pro', $out['meta']['bundles'][0]['slug']);
    }

    public function test_enable_disable_controllers_enforce_licence_dependencies_and_limits()
    {
        $this->app->instance(\Illuminate\Contracts\Auth\Access\Gate::class, new class {
            public function authorize($ability, $arguments = [])
            {
                return true; // the owner check is ModulesPolicy's job; these tests cover the module rules
            }
        });

        $now = time();
        $service = $this->connectWith($this->token(['ent' => [
            ['m' => 'accounting', 'st' => 'active', 'plan' => 'pro', 'src' => 'marketplace', 'exp' => $now + 86400 * 90, 'cmp' => ['*'], 'lim' => ['companies' => 1]],
            ['m' => 'banking', 'st' => 'active', 'plan' => 'pro', 'src' => 'marketplace', 'exp' => $now + 86400 * 90, 'cmp' => ['*'], 'lim' => []],
        ]]));

        $call = function ($controller, string $slug, int $company) use ($service) {
            $request = \Illuminate\Http\Request::create('/x', 'POST');
            $request->headers->set('company', (string) $company);
            $user = (new \Crater\Models\User())->forceFill(['id' => 9]);
            app()->instance('request', $request); // rebinding installs the auth resolver…
            $request->setUserResolver(function () use ($user) { // …so set ours afterwards
                return $user;
            });
            $service->forgetMemo();
            $response = (new $controller())($request, $slug, $service);

            return [$response->getStatusCode(), json_decode($response->getContent(), true)];
        };

        $enable = \Crater\Http\Controllers\V1\Admin\Modules\EnableModuleController::class;
        $disable = \Crater\Http\Controllers\V1\Admin\Modules\DisableModuleController::class;

        [$code, $body] = $call($enable, 'purchases', 3);
        $this->assertSame(402, $code);                       // not in the licence
        $this->assertSame('module_not_licensed', $body['error']);

        [$code, $body] = $call($enable, 'nope', 3);
        $this->assertSame(404, $code);

        [$code, $body] = $call($enable, 'banking', 3);
        $this->assertSame(422, $code);                       // accounting must be on first
        $this->assertSame('dependency_missing', $body['error']);
        $this->assertSame(['accounting'], $body['missing']);

        [$code, $body] = $call($enable, 'accounting', 3);
        $this->assertSame(200, $code);
        $this->assertTrue($body['state']['allowed']);

        [$code, $body] = $call($enable, 'accounting', 4);
        $this->assertSame(422, $code);                       // plan covers 1 company
        $this->assertSame('company_limit_reached', $body['error']);

        [$code] = $call($enable, 'banking', 3);
        $this->assertSame(200, $code);

        [$code, $body] = $call($disable, 'accounting', 3);
        $this->assertSame(422, $code);                       // banking still depends on it
        $this->assertSame('dependents_enabled', $body['error']);

        [$code] = $call($disable, 'banking', 3);
        $this->assertSame(200, $code);
        [$code, $body] = $call($disable, 'accounting', 3);
        $this->assertSame(200, $code);
        $this->assertSame('disabled', $body['state']['status']);
        $this->assertDatabaseHas('licence_events', ['type' => 'disabled', 'slug' => 'accounting']);
    }

    public function test_remote_install_endpoints_are_disabled_and_reserved_settings_are_protected()
    {
        $this->app->instance(\Illuminate\Contracts\Auth\Access\Gate::class, new class {
            public function authorize($ability, $arguments = [])
            {
                return true; // the owner check is ModulesPolicy's job; these tests cover the module rules
            }
        });

        try {
            (new \Crater\Http\Controllers\V1\Admin\Modules\DownloadModuleController())(\Illuminate\Http\Request::create('/x', 'POST'));
            $this->fail('remote install must be refused');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            $this->assertSame(410, $e->getResponse()->getStatusCode());
        }

        $this->assertTrue(MarketplaceSettings::isReserved('api_token'));
        $this->assertTrue(MarketplaceSettings::isReserved('marketplace_install_token'));
        $this->assertFalse(MarketplaceSettings::isReserved('login_page_logo'));
    }

    // ---------------------------------------------------------------------------------------------

    protected function assertReason(string $reason, callable $fn): void
    {
        try {
            $fn();
        } catch (LicenceException $e) {
            $this->assertSame($reason, $e->reason);

            return;
        }

        $this->fail("expected LicenceException({$reason})");
    }
}
