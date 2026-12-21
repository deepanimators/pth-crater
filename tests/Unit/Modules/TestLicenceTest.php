<?php

namespace Tests\Unit\Modules;

use Crater\Models\CompanyModule;
use Crater\Support\Modules\EntitlementService;
use Crater\Support\Modules\LicenceException;
use Crater\Support\Modules\LicenseVerifier;
use Crater\Support\Modules\MarketplaceClient;
use Crater\Support\Modules\MarketplaceSettings;
use Crater\Support\Modules\ModuleRegistry;
use Crater\Support\Modules\TestKeys;
use Crater\Support\Modules\TestLicenceMinter;
use Crater\Support\Modules\TestMarketplace\DummyMarketplace;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Throwaway test licences (modules:test-licence, modules:test-marketplace). sqlite :memory:, throwaway RSA
 * keys, no network, never touches a real database.
 */
class TestLicenceTest extends TestCase
{
    protected $testKey;
    protected $testPub;
    protected $realKey;
    protected $realPub;
    protected $keyFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'), 'tests must run on sqlite');

        $this->testKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->testPub = openssl_pkey_get_details($this->testKey)['key'];
        $this->realKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->realPub = openssl_pkey_get_details($this->realKey)['key'];

        openssl_pkey_export($this->testKey, $pem);
        $this->keyFile = tempnam(sys_get_temp_dir(), 'tnk');
        file_put_contents($this->keyFile, $pem);
        putenv('MARKETPLACE_TEST_PRIVATE_KEY_PATH='.$this->keyFile);
        putenv('MARKETPLACE_TEST_INSTALL_TOKEN=tnk_test_'.str_repeat('a', 40));

        $this->setKeys(true);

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
        (include_once base_path('database/migrations/2026_12_22_000000_create_module_kernel_tables.php'));
        (new \CreateModuleKernelTables())->up();

        $this->forgetServices();
    }

    protected function tearDown(): void
    {
        putenv('MARKETPLACE_TEST_PRIVATE_KEY_PATH');
        putenv('MARKETPLACE_TEST_INSTALL_TOKEN');
        @unlink($this->keyFile);

        parent::tearDown();
    }

    protected function setKeys(bool $testEnabled): void
    {
        config([
            'marketplace.keys' => TestKeys::filter([
                'tn-real-1' => ['alg' => 'RS256', 'pem' => $this->realPub],
                TestKeys::KID => ['alg' => 'RS256', 'pem' => $this->testPub],
            ], $testEnabled),
            'marketplace.test_keys_enabled' => $testEnabled,
            'marketplace.issuer' => 'https://tucnow.in',
            'marketplace.audience' => 'tucbook-installation',
            'marketplace.url' => 'https://tucnow.in',
            'marketplace.grandfathered_company_ids' => [1, 2],
            'marketplace.allow_local_grants' => false,
        ]);
    }

    protected function forgetServices(): void
    {
        foreach ([MarketplaceSettings::class, EntitlementService::class, MarketplaceClient::class, LicenseVerifier::class, ModuleRegistry::class] as $c) {
            $this->app->forgetInstance($c);
        }
    }

    protected function enable(int $company, string $slug): void
    {
        CompanyModule::updateOrCreate(['company_id' => $company, 'slug' => $slug], ['enabled' => true]);
        app(EntitlementService::class)->forgetMemo();
    }

    protected function state(string $slug, int $company): array
    {
        $service = app(EntitlementService::class);
        $service->forgetMemo();

        return $service->state($slug, $company);
    }

    protected function store(array $args = [])
    {
        $this->artisan('modules:test-licence', array_merge(['--store' => true], $args))->assertExitCode(0);
        $this->forgetServices();
    }

    // -- helpers: key gating ----------------------------------------------------------------------

    public function test_test_keys_are_only_enabled_in_test_mode_and_in_production_only_with_the_extra_flag()
    {
        $this->assertFalse(TestKeys::enabled(false, false, false));
        $this->assertTrue(TestKeys::enabled(true, false, false));
        $this->assertFalse(TestKeys::enabled(true, true, false));   // production without the flag
        $this->assertTrue(TestKeys::enabled(true, true, true));
        $this->assertFalse(TestKeys::enabled(false, true, true));   // flag alone is not enough

        $keys = ['tn-real-1' => ['pem' => 'x'], TestKeys::KID => ['pem' => 'y']];
        $this->assertArrayNotHasKey(TestKeys::KID, TestKeys::filter($keys, false));
        $this->assertArrayHasKey('tn-real-1', TestKeys::filter($keys, false));
        $this->assertArrayHasKey(TestKeys::KID, TestKeys::filter($keys, true));
    }

    public function test_test_kid_is_rejected_when_disabled_but_the_real_kid_is_unaffected()
    {
        $now = time();
        $common = ['issuer' => 'https://tucnow.in', 'audience' => 'tucbook-installation', 'installation_id' => 'iid-1', 'modules' => ['accounting']];
        [$testJwt] = TestLicenceMinter::mint($common + ['kid' => TestKeys::KID, 'key' => $this->testKey]);
        [$realJwt] = TestLicenceMinter::mint($common + ['kid' => 'tn-real-1', 'key' => $this->realKey]);

        // enabled: both verify
        $v = new LicenseVerifier(config('marketplace.keys'), 'https://tucnow.in', 'tucbook-installation', 300);
        $this->assertSame(TestKeys::KID, $v->verify($testJwt, 'iid-1')['_kid']);
        $this->assertSame('tn-real-1', $v->verify($realJwt, 'iid-1')['_kid']);

        // "production without the allow flag": key filtered out, and the verifier guard rejects test kids either way (even if the key leaked into config)
        $this->setKeys(false);
        $v = new LicenseVerifier(config('marketplace.keys'), 'https://tucnow.in', 'tucbook-installation', 300);
        $this->assertSame('tn-real-1', $v->verify($realJwt, 'iid-1')['_kid']);
        $this->assertLicenceError('test_key_disabled', $v, $testJwt);

        $leaky = new LicenseVerifier([TestKeys::KID => ['alg' => 'RS256', 'pem' => $this->testPub]], 'https://tucnow.in', 'tucbook-installation', 300);
        $this->assertLicenceError('test_key_disabled', $leaky, $testJwt);
    }

    protected function assertLicenceError(string $reason, LicenseVerifier $v, string $jwt): void
    {
        try {
            $v->verify($jwt, 'iid-1');
            $this->fail('expected a LicenceException');
        } catch (LicenceException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    // -- modules:test-licence ---------------------------------------------------------------------

    public function test_command_is_a_dry_run_by_default_and_stores_nothing()
    {
        $this->artisan('modules:test-licence', ['--company' => [3], '--modules' => 'accounting'])->assertExitCode(0);
        $this->forgetServices();

        $this->assertNull(app(MarketplaceSettings::class)->licenseToken());
        $this->assertFalse(app(MarketplaceSettings::class)->connected());
        $this->assertSame('locked', $this->state('accounting', 3)['status']);
    }

    public function test_command_mints_a_verifiable_licence_for_company_3_and_only_for_company_3()
    {
        $this->store(['--company' => [3], '--modules' => 'accounting,banking']);

        $settings = app(MarketplaceSettings::class);
        $this->assertTrue($settings->connected());
        $this->assertSame('tnk_test_'.str_repeat('a', 40), $settings->installToken());
        $claims = app(EntitlementService::class)->claims();
        $this->assertNotNull($claims, 'the stored licence must verify');
        $this->assertSame(TestKeys::KID, $claims['_kid']);

        // licensed but still needs enabling per company (owner action)
        $s = $this->state('accounting', 3);
        $this->assertTrue($s['entitled']);
        $this->assertSame('disabled', $s['status']);

        $this->enable(3, 'accounting');
        $this->enable(3, 'banking');
        $this->assertSame('active', $this->state('accounting', 3)['status']);
        $this->assertTrue($this->state('banking', 3)['allowed']);

        // bound to company 3 only
        $this->assertFalse($this->state('accounting', 4)['entitled']);
        // purchases was not part of the licence
        $this->assertFalse($this->state('purchases', 3)['entitled']);
        // grandfathered tenants stay open regardless
        $this->assertTrue($this->state('accounting', 1)['allowed']);
    }

    public function test_command_defaults_to_all_companies_and_all_modules()
    {
        $this->store();

        foreach (['accounting', 'banking', 'purchases', 'audit-log', 'ai-assistant'] as $slug) {
            $this->assertTrue($this->state($slug, 7)['entitled'], $slug);
        }
    }

    public function test_revoke_removes_the_licence_and_blocks_the_old_token()
    {
        $this->store(['--company' => [3], '--modules' => 'accounting']);
        $this->enable(3, 'accounting');
        $this->assertTrue($this->state('accounting', 3)['allowed']);

        $oldToken = app(MarketplaceSettings::class)->licenseToken();
        $this->artisan('modules:test-licence', ['--revoke' => true])->assertExitCode(0);
        $this->forgetServices();

        $this->assertNull(app(MarketplaceSettings::class)->licenseToken());
        $s = $this->state('accounting', 3);
        $this->assertFalse($s['allowed']);
        $this->assertSame('not_entitled', $s['reason']);

        // putting the revoked token back does not work (jti is on the revoke list)
        app(MarketplaceSettings::class)->set('marketplace_license_token', $oldToken);
        $this->forgetServices();
        $this->assertFalse($this->state('accounting', 3)['allowed']);
    }

    public function test_status_variants_grace_expired_trial_and_suspended()
    {
        Route::middleware('module:accounting')->group(function () {
            Route::get('/_tl/read', function () {
                return 'ok';
            });
            Route::post('/_tl/write', function () {
                return 'ok';
            });
        });

        $headers = ['company' => '3'];

        // grace: still fully working, with the banner header
        $this->store(['--company' => [3], '--modules' => 'accounting', '--status' => 'grace']);
        $this->enable(3, 'accounting');
        $this->assertSame('grace', $this->state('accounting', 3)['status']);
        $this->withHeaders($headers)->getJson('/_tl/read')->assertOk()->assertHeader('X-Module-Grace-Until');

        // expired: read-only (reads pass, writes 402 module_read_only)
        $this->store(['--company' => [3], '--modules' => 'accounting', '--status' => 'expired']);
        $s = $this->state('accounting', 3);
        $this->assertSame('expired', $s['status']);
        $this->assertTrue($s['read_only']);
        $this->withHeaders($headers)->getJson('/_tl/read')->assertOk();
        $this->withHeaders($headers)->postJson('/_tl/write')->assertStatus(402)->assertJson(['error' => 'module_read_only']);

        // suspended: 402
        $this->store(['--company' => [3], '--modules' => 'accounting', '--status' => 'suspended']);
        $s = $this->state('accounting', 3);
        $this->assertSame('suspended', $s['status']);
        $this->assertFalse($s['allowed']);
        $this->withHeaders($headers)->getJson('/_tl/read')->assertStatus(402);

        // trial
        $this->store(['--company' => [3], '--modules' => 'accounting', '--status' => 'trial']);
        $this->assertSame('trial', $this->state('accounting', 3)['status']);

        // back to active
        $this->store(['--company' => [3], '--modules' => 'accounting', '--days' => 60]);
        $this->assertSame('active', $this->state('accounting', 3)['status']);
        $this->withHeaders($headers)->postJson('/_tl/write')->assertOk();
    }

    public function test_each_stored_licence_has_a_higher_version_than_the_previous()
    {
        $this->store(['--modules' => 'accounting']);
        $first = app(MarketplaceSettings::class)->licenseVersion();
        $this->store(['--modules' => 'accounting']);
        $this->assertGreaterThan($first, app(MarketplaceSettings::class)->licenseVersion());
    }

    public function test_command_refuses_when_test_keys_are_disabled_or_in_production_without_force()
    {
        // not enabled (e.g. production without MARKETPLACE_ALLOW_TEST_KEYS_IN_PRODUCTION)
        $this->setKeys(false);
        $this->artisan('modules:test-licence', ['--store' => true])->assertExitCode(1);
        $this->forgetServices();
        $this->assertFalse(app(MarketplaceSettings::class)->connected());

        // enabled, but APP_ENV=production and no --force-production --i-know
        $this->setKeys(true);
        $this->app['env'] = 'production';
        $this->artisan('modules:test-licence', ['--store' => true])->assertExitCode(1);
        $this->forgetServices();
        $this->assertFalse(app(MarketplaceSettings::class)->connected());

        // dry-run is still allowed in production-like env (nothing is written)
        $this->artisan('modules:test-licence', [])->assertExitCode(0);
    }

    // -- dummy marketplace --------------------------------------------------------------------------

    protected function dummy(array $cfg = []): DummyMarketplace
    {
        return new DummyMarketplace(array_merge([
            'key' => $this->testKey,
            'token' => 'tnk_test_'.str_repeat('a', 40),
            'state_file' => sys_get_temp_dir().'/tnk-state-'.uniqid().'.json',
        ], $cfg));
    }

    protected function auth(array $extra = []): array
    {
        return array_merge(['Authorization' => 'Bearer tnk_test_'.str_repeat('a', 40), 'X-Installation-Id' => 'iid-9'], $extra);
    }

    public function test_dummy_marketplace_accepts_only_the_dummy_token_and_issues_verifiable_licences()
    {
        $mp = $this->dummy(['modules' => ['accounting']]);

        $this->assertSame(401, $mp->respond('GET', '/api/v1/ping', ['Authorization' => 'Bearer wrong'])[0]);
        [$status, , $body] = $mp->respond('GET', '/api/v1/ping', $this->auth());
        $this->assertSame(200, $status);
        $this->assertSame('acct_test', json_decode($body, true)['account']['id']);

        $this->assertSame(200, $mp->respond('POST', '/api/v1/installations/register', $this->auth(), json_encode(['installation_id' => 'iid-9']))[0]);
        $this->assertSame(5, count(json_decode($mp->respond('GET', '/api/v1/modules', $this->auth())[2], true)['data']));

        [$status, , $body] = $mp->respond('GET', '/api/v1/entitlements?installation_id=iid-9&companies=c_aa', $this->auth());
        $this->assertSame(200, $status);
        $data = json_decode($body, true);
        $claims = (new LicenseVerifier(config('marketplace.keys'), 'https://tucnow.in', 'tucbook-installation', 300))->verify($data['token'], 'iid-9');
        $this->assertSame(['accounting'], array_column($claims['ent'], 'm'));
    }

    public function test_dummy_marketplace_checkout_flow_grants_the_purchased_module()
    {
        $mp = $this->dummy(['modules' => [], 'base' => 'http://127.0.0.1:8899']);
        $verify = function () use ($mp) {
            $data = json_decode($mp->respond('GET', '/api/v1/entitlements?installation_id=iid-9', $this->auth())[2], true);

            return array_column((new LicenseVerifier(config('marketplace.keys'), 'https://tucnow.in', 'tucbook-installation', 300))->verify($data['token'], 'iid-9')['ent'], 'm');
        };

        $this->assertSame([], $verify());

        [$status, , $body] = $mp->respond('POST', '/api/v1/checkout', $this->auth(), json_encode(['items' => [['module' => 'banking', 'plan' => 'pro']]]));
        $this->assertSame(201, $status);
        $checkout = json_decode($body, true);
        $this->assertStringStartsWith('http://127.0.0.1:8899/checkout/chk_', $checkout['url']);
        $this->assertSame('pending', json_decode($mp->respond('GET', '/api/v1/checkout/'.$checkout['checkout_id'], $this->auth())[2], true)['status']);

        $mp->respond('GET', '/checkout/'.$checkout['checkout_id'].'/pay');
        $this->assertSame('paid', json_decode($mp->respond('GET', '/api/v1/checkout/'.$checkout['checkout_id'], $this->auth())[2], true)['status']);
        $this->assertSame(['banking'], $verify());
    }

    public function test_connect_through_the_real_client_against_the_dummy_marketplace_responses()
    {
        $mp = $this->dummy(['modules' => ['accounting', 'purchases']]);

        // Route the platform's HTTP client to the dummy marketplace implementation (no network).
        \Illuminate\Support\Facades\Http::fake(function ($request) use ($mp) {
            $headers = [];
            foreach ($request->headers() as $k => $v) {
                $headers[$k] = is_array($v) ? $v[0] : $v;
            }
            [$status, $out, $body] = $mp->respond($request->method(), (string) parse_url($request->url(), PHP_URL_PATH).(parse_url($request->url(), PHP_URL_QUERY) ? '?'.parse_url($request->url(), PHP_URL_QUERY) : ''), $headers, (string) $request->body());

            return \Illuminate\Support\Facades\Http::response($body, $status, $out);
        });

        $service = app(EntitlementService::class);
        $result = $service->connect('tnk_test_'.str_repeat('a', 40));

        $this->assertTrue($result['ok'], (string) ($result['error'] ?? ''));
        $this->enable(3, 'accounting');
        $this->assertSame('active', $this->state('accounting', 3)['status']);
        $this->assertFalse($this->state('banking', 3)['entitled']);
    }
}
