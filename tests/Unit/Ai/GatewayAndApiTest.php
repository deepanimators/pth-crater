<?php

namespace Tests\Unit\Ai;

use Crater\Models\User;
use Crater\Support\Modules\EntitlementService;
use Crater\Support\Modules\LicenseVerifier;
use Crater\Support\Modules\MarketplaceClient;
use Crater\Support\Modules\MarketplaceSettings;
use Crater\Support\Modules\ModuleRegistry;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Modules\AiAssistant\Contracts\AiProvider;
use Modules\AiAssistant\Contracts\OcrProvider;
use Modules\AiAssistant\Services\AiUnavailable;
use Modules\AiAssistant\Services\Providers\FakeProvider as F;
use Modules\AiAssistant\Services\Providers\GatewayProvider;
use Modules\AiAssistant\Services\Providers\UnconfiguredOcrProvider;
use Modules\AiAssistant\Services\Providers\UnconfiguredProvider;

/** Provider abstraction (HTTP faked, no real call) and the HTTP surface: licence gate, abilities, validation, error mapping. */
class GatewayAndApiTest extends AiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['marketplace.grandfathered_company_ids' => [1, 2], 'marketplace.allow_local_grants' => false]);
        Schema::create('settings', function ($t) {
            $t->id();
            $t->string('option');
            $t->text('value')->nullable();
            $t->timestamps();
        });
        (include_once base_path('database/migrations/2026_12_22_000000_create_module_kernel_tables.php'));
        (new \CreateModuleKernelTables())->up();
        // non-owners are checked through Rbac (Bouncer abilities), so the Bouncer tables must exist
        (include_once base_path('database/migrations/2021_06_28_105334_create_bouncer_tables.php'));
        (new \CreateBouncerTables())->up();
        if (! Schema::hasTable('users')) {
            Schema::create('users', function ($t) {
                $t->id();
            });
        }
        foreach ([EntitlementService::class, MarketplaceSettings::class, MarketplaceClient::class, LicenseVerifier::class, ModuleRegistry::class] as $abstract) {
            $this->app->forgetInstance($abstract);
        }
        DB::table('companies')->insert(['id' => 3, 'name' => 'C']);

        Route::prefix('/_ai')->middleware('module:ai-assistant')->group(base_path('Modules/AiAssistant/Routes/api.php'));
    }

    protected function as(bool $owner, int $company = 1)
    {
        $user = new class extends User {
            public $owner = true;

            protected $table = 'users';
            public $allowed = false;

            public function isOwner()
            {
                return $this->owner;
            }

            public function can($abilities, $arguments = [])
            {
                return $this->allowed && $abilities === 'use ai assistant';
            }
        };
        $user->id = 7;
        $user->owner = $owner;

        return $this->actingAs($user)->withHeaders(['company' => (string) $company]);
    }

    // ---------------------------------------------------------------- provider abstraction

    public function test_gateway_provider_speaks_openai_compatible_chat_completions()
    {
        config(['ai.gateway.base_url' => 'https://gateway.example.test/v1', 'ai.gateway.api_key' => 'sk-test-key', 'ai.models.chat' => 'some/model',
            'ai.gateway.provider_options' => '{"gateway":{"only":["eu-provider"]}}']);
        Http::swap(new HttpFactory());
        Http::fake(['gateway.example.test/*' => Http::response([
            'model' => 'some/model',
            'choices' => [['message' => ['content' => null, 'tool_calls' => [['id' => 'abc', 'type' => 'function', 'function' => ['name' => 'search_invoices', 'arguments' => '{"query":"INV"}']]]]]],
            'usage' => ['prompt_tokens' => 11, 'completion_tokens' => 4],
        ], 200)]);

        $r = (new GatewayProvider())->chat([['role' => 'user', 'content' => 'hi']], [['type' => 'function', 'function' => ['name' => 'search_invoices']]]);

        $this->assertSame([['id' => 'abc', 'name' => 'search_invoices', 'arguments' => ['query' => 'INV']]], $r->toolCalls);
        $this->assertSame(15, $r->totalTokens());
        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://gateway.example.test/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer sk-test-key')
                && $request['model'] === 'some/model'
                && $request['providerOptions'] === ['gateway' => ['only' => ['eu-provider']]]
                && $request['tool_choice'] === 'auto';
        });
    }

    public function test_gateway_fails_closed_without_leaking_provider_bodies()
    {
        try {
            (new GatewayProvider())->chat([['role' => 'user', 'content' => 'hi']]);
            $this->fail('not configured');
        } catch (AiUnavailable $e) {
            $this->assertStringContainsString('not configured', $e->getMessage());
        }

        config(['ai.gateway.base_url' => 'https://gateway.example.test/v1', 'ai.gateway.api_key' => 'k', 'ai.models.chat' => 'm']);
        Http::swap(new HttpFactory());
        Http::fake(['*' => Http::response('{"error":"secret internal detail sk-live-123"}', 500)]);
        try {
            (new GatewayProvider())->chat([['role' => 'user', 'content' => 'hi']]);
            $this->fail('500');
        } catch (AiUnavailable $e) {
            $this->assertStringNotContainsString('sk-live-123', $e->getMessage());
        }

        // default wiring: with nothing configured every AI call fails closed (no provider, no OCR)
        config(['ai.provider' => 'none', 'ai.ocr_provider' => 'none']);
        $this->app->forgetInstance(AiProvider::class);
        $this->app->forgetInstance(OcrProvider::class);
        $this->assertInstanceOf(UnconfiguredProvider::class, $this->app->make(AiProvider::class));
        $this->assertInstanceOf(UnconfiguredOcrProvider::class, $this->app->make(OcrProvider::class));
        $this->expectException(AiUnavailable::class);
        (new UnconfiguredOcrProvider())->extract(['file_key' => 'x']);
    }

    // ---------------------------------------------------------------- HTTP

    public function test_licence_gate_abilities_validation_and_error_mapping()
    {
        // module not licensed for company 3
        $this->as(true, 3)->postJson('/_ai/chat', ['message' => 'hi'])->assertStatus(402)->assertJson(['error' => 'module_not_licensed', 'module' => 'ai-assistant']);

        // a normal user without the ability is refused; the owner may use it
        $this->as(false)->postJson('/_ai/chat', ['message' => 'hi'])->assertStatus(403);

        // AI is opt-in: owner enables it with consent; only the owner may
        $this->as(true)->postJson('/_ai/chat', ['message' => 'hi'])->assertStatus(403)->assertJson(['error' => 'ai_disabled', 'reason' => 'not_enabled']);
        $this->as(false)->putJson('/_ai/settings', ['enabled' => true, 'accept_notice_version' => 'v1'])->assertStatus(403);
        $this->as(true)->putJson('/_ai/settings', ['enabled' => true])->assertStatus(422)->assertJson(['error' => 'consent_required']);
        $this->as(true)->putJson('/_ai/settings', ['enabled' => true, 'accept_notice_version' => 'v1', 'monthly_token_limit' => 5000])
            ->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.monthly_token_limit', 5000);
        $this->assertNotEmpty($this->audit->of('AiSettings', 'updated'));

        // validation: bad roles in history, oversized message
        $this->as(true)->postJson('/_ai/chat', ['message' => 'hi', 'history' => [['role' => 'system', 'content' => 'x']]])->assertStatus(422);
        $this->as(true)->postJson('/_ai/chat', ['message' => str_repeat('a', 4001)])->assertStatus(422);
        $this->as(true)->postJson('/_ai/chat', [])->assertStatus(422);

        // happy path through the fake provider
        $this->provider->push(F::say('Hello from the fake model', 100, 20));
        $this->as(true)->postJson('/_ai/chat', ['message' => 'hi'])->assertOk()
            ->assertJsonPath('data.answer', 'Hello from the fake model')->assertJsonPath('data.usage.used', 120);
        $this->as(true)->getJson('/_ai/usage')->assertOk()->assertJsonPath('data.used', 120);

        // company 2 has its own (off) settings and an empty usage ledger
        $this->as(true, 2)->postJson('/_ai/chat', ['message' => 'hi'])->assertStatus(403)->assertJson(['reason' => 'not_enabled']);
        $this->as(true, 2)->getJson('/_ai/usage')->assertJsonPath('data.used', 0);

        // budget -> 429 ; provider down -> 503 ; kill switch -> 403
        DB::table('ai_settings')->where('company_id', 1)->update(['monthly_token_limit' => 130]);
        $this->as(true)->postJson('/_ai/chat', ['message' => 'hi'])->assertStatus(429)->assertJson(['error' => 'ai_budget_exceeded']);
        DB::table('ai_settings')->where('company_id', 1)->update(['monthly_token_limit' => 100000]);
        $this->provider->push(function () {
            throw new AiUnavailable();
        });
        $this->as(true)->postJson('/_ai/chat', ['message' => 'hi'])->assertStatus(503)->assertJson(['error' => 'ai_unavailable']);
        $this->as(true)->putJson('/_ai/settings', ['kill_switch' => true])->assertOk();
        $this->as(true)->postJson('/_ai/chat', ['message' => 'hi'])->assertStatus(403)->assertJson(['reason' => 'kill_switch']);
    }

    public function test_proposal_and_extraction_endpoints()
    {
        $this->enable(1);
        DB::table('vendors')->insert(['id' => 5, 'company_id' => 1, 'name' => 'Sample Supplies Pvt Ltd']);

        $extracted = $this->as(true)->postJson('/_ai/extract-bill', ['file_key' => 'ai-uploads/1/bill.pdf', 'mime' => 'application/pdf'])->assertOk();
        $this->assertTrue($extracted->json('data.validation.ok'));
        $proposal = $extracted->json('data.proposal_id');
        $this->assertNotNull($proposal);

        $this->as(true)->postJson('/_ai/extract-bill', ['file_key' => 'ai-uploads/2/bill.pdf', 'mime' => 'application/pdf'])->assertStatus(422)->assertJson(['error' => 'invalid_file_key']);

        $this->as(true)->getJson('/_ai/proposals?status=pending')->assertOk()->assertJsonCount(1, 'data');
        $this->as(true, 2)->getJson('/_ai/proposals')->assertOk()->assertJsonCount(0, 'data');
        $this->as(true, 2)->postJson("/_ai/proposals/$proposal/confirm")->assertStatus(404);
        $this->assertSame([], RecordingExecutor::$calls);

        $this->as(true)->postJson("/_ai/proposals/$proposal/confirm")->assertOk()->assertJsonPath('data.status', 'DRAFT');
        $this->as(true)->postJson("/_ai/proposals/$proposal/confirm")->assertStatus(422)->assertJson(['error' => 'proposal_not_pending']);
        $this->as(true)->postJson("/_ai/proposals/$proposal/reject")->assertStatus(422);
        $this->assertCount(1, RecordingExecutor::$calls);
    }
}
