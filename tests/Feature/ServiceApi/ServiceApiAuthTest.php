<?php

namespace Tests\Feature\ServiceApi;

use Crater\Services\ServiceApi\KeyManager;
use Crater\Services\ServiceApi\ServiceUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;

class ServiceApiAuthTest extends ServiceApiTestCase
{
    public function test_flag_off_means_404_everywhere()
    {
        config(['service_api.enabled' => false]);

        $this->api('GET', '/api/v1/service/ping')->assertStatus(404);
        $this->api('PUT', '/api/v1/service/customers/by-ref/x', [])->assertStatus(404);
        $this->get('/api/v1/service/pdf/invoice/1?expires=1&sig=x')->assertStatus(404);
    }

    public function test_missing_malformed_and_wrong_keys_are_401_invalid_key()
    {
        $this->api('GET', '/api/v1/service/ping', [], null)->assertStatus(401)->assertJson(['error' => 'invalid_key']);
        $this->api('GET', '/api/v1/service/ping', [], 'garbage')->assertStatus(401)->assertJson(['error' => 'invalid_key']);

        $p = KeyManager::parse($this->keys['all']);
        $wrong = 'tbk_live_'.$p['prefix'].'_'.str_repeat('A', 43);
        $this->api('GET', '/api/v1/service/ping', [], $wrong)->assertStatus(401)->assertJson(['error' => 'invalid_key']);

        $unknown = 'tbk_live_zzzzzzzz_'.$p['secret'];
        $this->api('GET', '/api/v1/service/ping', [], $unknown)->assertStatus(401)->assertJson(['error' => 'invalid_key']);
    }

    public function test_only_the_hash_is_stored()
    {
        $row = $this->keyModel($this->keys['all']);
        $secret = KeyManager::parse($this->keys['all'])['secret'];
        $this->assertSame(hash('sha256', $secret), $row->key_hash);
        $this->assertStringNotContainsString($secret, json_encode(DB::table('service_api_keys')->where('id', $row->id)->first()));
    }

    public function test_revoked_and_expired_keys()
    {
        $revoked = $this->makeKey(['documents:read']);
        $this->keyModel($revoked)->update(['revoked_at' => now()]);
        $this->api('GET', '/api/v1/service/ping', [], $revoked)->assertStatus(401)->assertJson(['error' => 'key_revoked']);

        $expired = $this->makeKey(['documents:read'], now()->subMinute());
        $this->api('GET', '/api/v1/service/ping', [], $expired)->assertStatus(401)->assertJson(['error' => 'key_expired']);

        $fresh = $this->makeKey(['documents:read'], now()->addDay());
        $this->api('GET', '/api/v1/service/ping', [], $fresh)->assertOk();
    }

    public function test_scope_is_enforced()
    {
        $readOnly = $this->makeKey(['documents:read']);
        $this->api('PUT', '/api/v1/service/customers/by-ref/hub:customer:x', ['name' => 'x'], $readOnly)->assertStatus(403)->assertJson(['error' => 'scope_missing']);
        $this->api('POST', '/api/v1/service/invoices', [], $readOnly)->assertStatus(403)->assertJson(['error' => 'scope_missing']);
        $this->api('GET', '/api/v1/service/documents/none', [], $readOnly)->assertStatus(404)->assertJson(['error' => 'document_not_found']);

        $invoicesOnly = $this->makeKey(['customers:write', 'invoices:write']);
        $cust = $this->customer();
        $body = $this->invoiceBody($cust, ['paid' => $this->paid(118000)]);
        $this->api('POST', '/api/v1/service/invoices', $body, $invoicesOnly)->assertStatus(403)->assertJson(['error' => 'scope_missing']);
    }

    public function test_company_header_mismatch_is_403_and_matching_or_absent_header_works()
    {
        $this->api('GET', '/api/v1/service/ping', [], 'all', ['company' => (string) (static::$companyId + 1)])
            ->assertStatus(403)->assertJson(['error' => 'company_mismatch']);

        $this->api('GET', '/api/v1/service/ping', [], 'all', ['company' => (string) static::$companyId])->assertOk();
        $this->api('GET', '/api/v1/service/ping')->assertOk();
    }

    public function test_ping_reports_company_gstin_and_scopes()
    {
        $this->api('GET', '/api/v1/service/ping')->assertOk()->assertJson([
            'company_id' => static::$companyId, 'company_name' => 'Service API Test Co', 'gstin' => static::$gstin,
        ])->assertJsonStructure(['scopes', 'key_expires_at', 'now']);
    }

    public function test_every_call_is_audited_without_bodies()
    {
        $cust = $this->customer();
        $ref = $this->ref();
        $this->api('POST', '/api/v1/service/invoices', $this->invoiceBody($cust, ['external_ref' => $ref, 'notes' => 'SECRET-NOTE-BODY']), 'all', ['Idempotency-Key' => 'audit-key-0001'])->assertStatus(201);
        $this->api('GET', '/api/v1/service/ping', [], 'bad')->assertStatus(401);

        $row = DB::table('service_api_audit')->where('external_ref', $ref)->first();
        $this->assertNotNull($row);
        $this->assertSame(201, (int) $row->status);
        $this->assertSame('audit-key-0001', $row->idempotency_key);
        $this->assertSame($this->keyModel($this->keys['all'])->id, (int) $row->key_id);
        $this->assertSame(static::$companyId, (int) $row->company_id);
        $this->assertStringNotContainsString('SECRET-NOTE-BODY', json_encode(DB::table('service_api_audit')->orderByDesc('id')->limit(20)->get()));
        $this->assertTrue(DB::table('service_api_audit')->whereNull('key_id')->where('status', 401)->exists(), 'failed attempts are audited too');
    }

    public function test_per_key_rate_limit_returns_429_with_retry_after()
    {
        config(['service_api.rate_limit' => 3]);
        $key = $this->makeKey(['documents:read']);
        RateLimiter::clear('svc-key:'.$this->keyModel($key)->id);

        foreach (range(1, 3) as $i) {
            $this->api('GET', '/api/v1/service/ping', [], $key)->assertOk();
        }
        $this->api('GET', '/api/v1/service/ping', [], $key)->assertStatus(429)->assertJson(['error' => 'rate_limited'])->assertHeader('Retry-After');
        // other keys are unaffected
        $this->api('GET', '/api/v1/service/ping')->assertOk();
    }

    public function test_service_user_cannot_log_in_has_no_tokens_and_no_abilities()
    {
        $this->api('GET', '/api/v1/service/ping')->assertOk();
        $user = ServiceUser::forCompany(static::$companyId);

        $this->assertTrue(ServiceUser::isServiceUser($user));
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
        $this->assertFalse(Gate::forUser($user)->allows('view accounting'));
        $this->assertFalse(Gate::forUser($user)->allows('manage accounting'));

        $this->json('POST', '/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'x'])->assertStatus(422);
    }

    public function test_a_service_key_is_not_a_login_for_the_admin_api()
    {
        $this->withHeaders(['Authorization' => 'Bearer '.$this->keys['all'], 'company' => (string) static::$companyId])
            ->getJson('/api/v1/invoices')->assertStatus(401);
    }

    public function test_post_without_a_valid_idempotency_key_is_rejected()
    {
        $this->api('POST', '/api/v1/service/invoices', [], 'all', ['Idempotency-Key' => 'short'])->assertStatus(422)->assertJson(['error' => 'idempotency_key_required']);
        $this->withHeaders(['Authorization' => 'Bearer '.$this->keys['all']])->postJson('/api/v1/service/invoices', [])->assertStatus(422)->assertJson(['error' => 'idempotency_key_required']);
    }
}
