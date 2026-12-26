<?php

namespace Tests\Unit\Modules;

use Crater\Services\Accounting\PlaidClient;
use Crater\Support\Modules\EntitlementService;
use Crater\Support\Modules\HubCredentialClient;
use Crater\Support\Modules\MarketplaceClient;
use Crater\Support\Modules\MarketplaceSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\AiAssistant\Services\Providers\GatewayProvider;
use Modules\GstCompliance\Gsp\Adapters\FakeGsp;
use Modules\GstCompliance\Gsp\CredentialStore;
use Modules\GstCompliance\Gsp\GspClient;
use Modules\GstCompliance\Gsp\GspException;
use Modules\GstCompliance\Gsp\GspGateway;
use Modules\GstCompliance\Gsp\GspManager;
use Modules\GstCompliance\Gsp\GspSession;
use Tests\TestCase;

/** Hub-managed credentials: token cache, graceful fallbacks, and the hub -> local row -> env order of the 3 consumers. */
class HubCredentialsTest extends TestCase
{
    const TOKEN = 'svc.jwt.SECRETTOKEN';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'marketplace.url' => 'https://tucnow.in', 'marketplace.http.retries' => 0, 'marketplace.http.retry_sleep_ms' => 1,
            'marketplace.credentials.enabled' => true,
            'marketplace.credentials.proxy' => ['ai' => 'https://tucnow.in/proxy/ai', 'gsp' => 'https://tucnow.in/proxy/gsp', 'plaid' => 'https://tucnow.in/proxy/plaid'],
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        ]);
        $this->app->forgetInstance('encrypter');
        \Illuminate\Support\Facades\Crypt::clearResolvedInstances();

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
        (include_once base_path('database/migrations/2026_12_24_100000_create_usage_spool_table.php'));
        (new \CreateUsageSpoolTable())->up();
        (include_once base_path('Modules/GstCompliance/Database/Migrations/2026_12_28_100000_create_gst_compliance_tables.php'));
        (new \CreateGstComplianceTables())->up();

        foreach ([EntitlementService::class, MarketplaceSettings::class, MarketplaceClient::class, HubCredentialClient::class] as $abstract) {
            $this->app->forgetInstance($abstract);
        }
        $s = app(MarketplaceSettings::class);
        $s->set('marketplace_installation_id', '3f1c2d5e-9a47-4c0b-8e51-7b2c0d9f1a66');
        $s->setInstallToken(str_repeat('t', 24));
    }

    /** Replace the fake factory (stubs registered earlier would otherwise win and recorded requests would persist). */
    private function fake($stubs = null)
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake($stubs);
    }

    private function hubOk(int $ttl = 120)
    {
        return Http::response(['token' => self::TOKEN, 'expires_at' => date('c', time() + $ttl), 'limits' => []], 200);
    }

    private function tokenCalls(): int
    {
        return Http::recorded(function (Request $r) {
            return strpos($r->url(), '/service-tokens') !== false;
        })->count();
    }

    private function hub(): HubCredentialClient
    {
        return app(HubCredentialClient::class);
    }

    public function test_fetches_a_token_with_the_company_handle_and_caches_it_encrypted()
    {
        Http::fake(['tucnow.in/api/v1/service-tokens' => $this->hubOk(120)]);

        $this->assertSame(self::TOKEN, $this->hub()->token('banking', 1, ['bank_feed']));
        $this->assertSame(self::TOKEN, $this->hub()->token('banking', 1, ['bank_feed']));
        $this->assertSame(1, $this->tokenCalls(), 'second call is a cache hit');

        Http::assertSent(function (Request $r) {
            $b = json_decode($r->body(), true);

            return $b['module'] === 'banking' && $b['scope'] === ['bank_feed'] && $b['ttl'] === 120
                && preg_match('/^c_[0-9a-f]{8}$/', $b['company']) === 1 && $r->method() === 'POST';
        });
        $raw = Cache::get('hubcred:'.sha1('1|banking|bank_feed'));
        $this->assertNotNull($raw);
        $this->assertStringNotContainsString(self::TOKEN, $raw, 'cached value is encrypted');
        $this->assertSame(1, DB::table('usage_spool')->where('metric', 'credential_token')->count());
    }

    public function test_cache_is_per_company_module_and_scope()
    {
        Http::fake(['tucnow.in/api/v1/service-tokens' => $this->hubOk()]);
        $this->hub()->token('banking', 1, ['bank_feed']);
        $this->hub()->token('banking', 2, ['bank_feed']);
        $this->hub()->token('e-invoicing', 1, ['irn']);
        $this->assertSame(3, $this->tokenCalls());
    }

    public function test_token_is_refreshed_once_it_is_within_30_seconds_of_expiry()
    {
        Http::fake(['tucnow.in/api/v1/service-tokens' => $this->hubOk(20)]); // life = 20 - 30 < 0: not cached
        $this->hub()->token('banking', 1, ['bank_feed']);
        $this->hub()->token('banking', 1, ['bank_feed']);
        $this->assertSame(2, $this->tokenCalls());

        Cache::flush();
        $this->fake(['tucnow.in/api/v1/service-tokens' => $this->hubOk(300)]);
        $this->hub()->token('banking', 1, ['bank_feed']);
        $this->hub()->token('banking', 1, ['bank_feed']);
        $this->assertSame(1, $this->tokenCalls(), 'long-lived token is served from cache (one fetch after the reset)');
    }

    public function test_disabled_flag_never_calls_the_hub()
    {
        config(['marketplace.credentials.enabled' => false]);
        Http::fake();
        $this->assertNull($this->hub()->token('banking', 1, ['bank_feed']));
        Http::assertNothingSent();
    }

    public function test_unlicensed_402_returns_null_and_is_negatively_cached()
    {
        Http::fake(['tucnow.in/api/v1/service-tokens' => Http::response(['error' => ['code' => 'module_not_licensed', 'message' => 'no']], 402)]);
        $this->assertNull($this->hub()->token('banking', 1, ['bank_feed']));
        $this->assertNull($this->hub()->token('banking', 1, ['bank_feed']));
        $this->assertSame(1, $this->tokenCalls());
    }

    public function test_hub_down_returns_null_without_throwing()
    {
        Http::fake(['tucnow.in/*' => Http::response('boom', 503)]);
        $this->assertNull($this->hub()->token('banking', 1, ['bank_feed']));

        $this->fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('down');
        });
        Cache::flush();
        $this->assertNull($this->hub()->token('banking', 1, ['bank_feed']));
    }

    public function test_unregistered_installation_returns_null()
    {
        app(MarketplaceSettings::class)->setInstallToken('');
        $this->app->forgetInstance(HubCredentialClient::class);
        Http::fake();
        $this->assertNull($this->hub()->token('banking', 1, ['bank_feed']));
        Http::assertNothingSent();
    }

    public function test_token_is_never_logged()
    {
        Log::shouldReceive('warning', 'info', 'error', 'debug')->never();
        Http::fake(['tucnow.in/api/v1/service-tokens' => $this->hubOk()]);
        $this->hub()->token('banking', 1, ['bank_feed']);
        $this->assertTrue(true);
    }

    // ------------------------------------------------------------------ consumer 1: AI gateway

    private function aiConfig()
    {
        config(['ai.gateway.base_url' => 'https://env.example.test/v1', 'ai.gateway.api_key' => 'env-key', 'ai.models.chat' => 'm']);
        $ok = ['model' => 'm', 'choices' => [['message' => ['content' => 'hi']]], 'usage' => []];

        return $ok;
    }

    public function test_ai_gateway_prefers_the_hub_then_falls_back_to_env()
    {
        $ok = $this->aiConfig();
        Http::fake(['tucnow.in/api/v1/service-tokens' => $this->hubOk(), 'tucnow.in/proxy/ai/*' => Http::response($ok), 'env.example.test/*' => Http::response($ok)]);

        $this->withHeaders(['company' => '1']);
        $this->app['request']->headers->set('company', '1');
        (new GatewayProvider())->chat([['role' => 'user', 'content' => 'x']]);
        Http::assertSent(function (Request $r) {
            return $r->url() === 'https://tucnow.in/proxy/ai/chat/completions' && $r->hasHeader('Authorization', 'Bearer '.self::TOKEN);
        });

        // 402: env gateway used
        Cache::flush();
        $this->fake(['tucnow.in/api/v1/service-tokens' => Http::response(['error' => ['code' => 'module_not_licensed']], 402), 'env.example.test/*' => Http::response($ok)]);
        (new GatewayProvider())->chat([['role' => 'user', 'content' => 'x']]);
        Http::assertSent(function (Request $r) {
            return $r->url() === 'https://env.example.test/v1/chat/completions' && $r->hasHeader('Authorization', 'Bearer env-key');
        });

        // disabled: env gateway, hub untouched
        config(['marketplace.credentials.enabled' => false]);
        $this->fake(['env.example.test/*' => Http::response($ok)]);
        (new GatewayProvider())->chat([['role' => 'user', 'content' => 'x']]);
        $this->assertSame(0, $this->tokenCalls());
    }

    // ------------------------------------------------------------------ consumer 2: GSP

    private function gstin(): string
    {
        return '27AAACO1234Z1Z5';
    }

    public function test_gsp_gateway_prefers_the_hub_adapter_then_the_company_row()
    {
        Http::fake([
            'tucnow.in/api/v1/service-tokens' => $this->hubOk(),
            'tucnow.in/proxy/gsp/generate-irn' => Http::response(['irn' => 'IRN1', 'ack_no' => '1']),
        ]);
        $store = app(CredentialStore::class);
        $store->save(1, $this->gstin(), 'fake', ['username' => 'u', 'password' => 'p']);
        $fake = new FakeGsp();
        app(GspManager::class)->extend('fake', $fake);
        $gateway = new GspGateway($store, app(GspManager::class), function () {
        });

        $out = $gateway->call(1, $this->gstin(), function (GspClient $c, GspSession $s) {
            return $c->generateIrn($s, ['a' => 1], 'key-1');
        });
        $this->assertSame('IRN1', $out['irn']);
        $this->assertSame(0, $fake->authCount, 'local credentials untouched when the hub answers');
        Http::assertSent(function (Request $r) {
            return $r->url() === 'https://tucnow.in/proxy/gsp/generate-irn' && $r->hasHeader('Authorization', 'Bearer '.self::TOKEN)
                && $r->hasHeader('Idempotency-Key', 'key-1') && $r['gstin'] === $this->gstin();
        });

        // hub down: per-company row (fake provider) is used
        Cache::flush();
        $this->fake(['tucnow.in/*' => Http::response('x', 503)]);
        $gateway->call(1, $this->gstin(), function (GspClient $c, GspSession $s) {
            return ['provider' => $s->credentials->provider];
        });
        $this->assertSame(1, $fake->authCount);
    }

    public function test_gsp_hub_errors_map_to_gsp_exception_kinds()
    {
        Http::fake([
            'tucnow.in/api/v1/service-tokens' => $this->hubOk(),
            'tucnow.in/proxy/gsp/*' => Http::response(['error' => ['code' => 'x', 'message' => 'bad payload']], 422),
        ]);
        $gateway = new GspGateway(app(CredentialStore::class), app(GspManager::class));
        try {
            $gateway->call(1, $this->gstin(), function (GspClient $c, GspSession $s) {
                return $c->getIrn($s, 'abc');
            });
            $this->fail('expected exception');
        } catch (GspException $e) {
            $this->assertSame(GspException::VALIDATION, $e->kind);
        }
    }

    public function test_gsp_describe_exposes_only_a_managed_flag_never_the_token()
    {
        Http::fake(['tucnow.in/api/v1/service-tokens' => $this->hubOk()]);
        app(CredentialStore::class)->save(1, $this->gstin(), 'cleartax', ['username' => 'u']);

        $rows = app(CredentialStore::class)->describe(1);
        $this->assertTrue($rows[0]['managed_by_tuc_now']);
        $this->assertStringNotContainsString(self::TOKEN, json_encode($rows));
    }

    // ------------------------------------------------------------------ consumer 3: Plaid

    public function test_plaid_prefers_the_hub_then_env()
    {
        config(['services.plaid.client_id' => 'cid', 'services.plaid.secret' => 'sec', 'services.plaid.env' => 'sandbox']);
        $this->app['request']->headers->set('company', '1');
        Http::fake(['tucnow.in/api/v1/service-tokens' => $this->hubOk(), 'tucnow.in/proxy/plaid/*' => Http::response(['added' => []]), 'sandbox.plaid.com/*' => Http::response(['added' => []])]);

        $plaid = new PlaidClient();
        $this->assertTrue($plaid->managedByHub());
        $plaid->sync('access-x', null);
        Http::assertSent(function (Request $r) {
            return $r->url() === 'https://tucnow.in/proxy/plaid/transactions/sync' && $r->hasHeader('Authorization', 'Bearer '.self::TOKEN)
                && ! isset($r['secret']) && ! isset($r['client_id']);
        });

        Cache::flush();
        $this->fake(['tucnow.in/*' => Http::response('x', 503), 'sandbox.plaid.com/*' => Http::response(['added' => []])]);
        $this->assertFalse($plaid->managedByHub());
        $this->assertTrue($plaid->configured(), 'env credentials still configure it');
        $plaid->sync('access-x', null);
        Http::assertSent(function (Request $r) {
            return $r->url() === 'https://sandbox.plaid.com/transactions/sync' && $r['secret'] === 'sec';
        });
    }

    public function test_plaid_unconfigured_without_hub_or_env()
    {
        config(['marketplace.credentials.enabled' => false, 'services.plaid.client_id' => null, 'services.plaid.secret' => null]);
        $this->assertFalse((new PlaidClient())->configured());
    }
}
