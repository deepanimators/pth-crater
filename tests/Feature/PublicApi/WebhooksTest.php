<?php

namespace Tests\Feature\PublicApi;

use Carbon\Carbon;
use Crater\Models\Invoice;
use Crater\Support\Cron\SchedulerRunner;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Modules\PublicApi\Models\WebhookDelivery;
use Modules\PublicApi\Models\WebhookEndpoint;
use Modules\PublicApi\Support\Ssrf;
use Modules\PublicApi\Support\WebhookDispatcher;
use Tests\Support\PublicApiTestCase;

/** Management API (keys + endpoints), outbox emission, drain/backoff/dead/replay, signature, SSRF. */
class WebhooksTest extends PublicApiTestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function asOwner($user, $company)
    {
        Sanctum::actingAs($user, ['*']);

        return $this->withHeaders(['company' => (string) $company->id, 'Accept' => 'application/json']);
    }

    protected function endpoint($company, array $events = ['customer.created'], string $url = 'https://hooks.example.test/in'): array
    {
        [$secret, $encrypted] = WebhookEndpoint::newSecret();
        $e = WebhookEndpoint::create(['company_id' => $company->id, 'url' => $url, 'events' => json_encode($events),
            'secret_encrypted' => $encrypted, 'status' => 'active']);

        return [$e, $secret];
    }

    // -- management: keys ----------------------------------------------------------------------------

    public function test_owner_creates_key_token_shown_once_and_can_revoke()
    {
        $r = $this->asOwner($this->ownerA, $this->companyA)->postJson('/api/v1/public-api/keys', [
            'name' => 'Zapier', 'scopes' => ['customers:read', 'invoices:read'], 'rate_limit_per_minute' => 60,
        ])->assertStatus(201);

        $token = $r->json('token');
        $this->assertMatchesRegularExpression('/^tbk_[A-Za-z0-9]{8}_[A-Za-z0-9]{40}$/', $token);
        $this->assertStringNotContainsString($token, json_encode(DB::table('public_api_keys')->get()));

        $list = $this->asOwner($this->ownerA, $this->companyA)->getJson('/api/v1/public-api/keys')->assertOk();
        $this->assertStringNotContainsString($token, $list->getContent());
        $this->assertSame(substr($token, 4, 8), $list->json('data.0.prefix'));

        $this->getJson('/api/public/v1/customers', $this->bearer($token))->assertOk();

        $this->asOwner($this->ownerA, $this->companyA)->deleteJson('/api/v1/public-api/keys/'.$r->json('data.id'))
            ->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->getJson('/api/public/v1/customers', $this->bearer($token))->assertStatus(401);
    }

    public function test_key_validation_and_cross_company_revoke_is_404()
    {
        $this->asOwner($this->ownerA, $this->companyA)->postJson('/api/v1/public-api/keys', ['name' => 'x', 'scopes' => ['*']])->assertStatus(422);
        $this->asOwner($this->ownerA, $this->companyA)->postJson('/api/v1/public-api/keys', ['name' => 'x', 'scopes' => ['invoices:delete']])->assertStatus(422);
        $this->asOwner($this->ownerA, $this->companyA)->postJson('/api/v1/public-api/keys', ['name' => 'x', 'scopes' => ['invoices:write', 'estimates:write', 'payments:write']])->assertStatus(201);

        [, $keyB] = $this->makeKey($this->companyB, ['customers:read']);
        $this->asOwner($this->ownerA, $this->companyA)->deleteJson('/api/v1/public-api/keys/'.$keyB->id)->assertStatus(404);
        $this->assertNull($keyB->fresh()->revoked_at);
    }

    public function test_non_owner_cannot_manage_keys()
    {
        $staff = \Crater\Models\User::create(['name' => 'Staff', 'email' => 'staff@example.test', 'role' => 'admin', 'password' => 'secret-pass-1']);
        $staff->companies()->attach($this->companyA->id);

        $this->asOwner($staff, $this->companyA)->postJson('/api/v1/public-api/keys', ['name' => 'x', 'scopes' => ['customers:read']])->assertStatus(403);
        $this->assertSame(0, DB::table('public_api_keys')->count());
    }

    // -- management: endpoints ---------------------------------------------------------------------------

    public function test_endpoint_secret_is_encrypted_and_shown_once()
    {
        $r = $this->asOwner($this->ownerA, $this->companyA)->postJson('/api/v1/public-api/webhooks/endpoints', [
            'url' => 'https://hooks.example.test/in', 'events' => ['customer.created', 'invoice.paid'],
        ])->assertStatus(201);

        $secret = $r->json('secret');
        $this->assertStringStartsWith('whsec_', $secret);
        $stored = DB::table('public_api_webhook_endpoints')->value('secret_encrypted');
        $this->assertStringNotContainsString($secret, $stored);
        $this->assertSame($secret, WebhookEndpoint::first()->secret());

        $list = $this->asOwner($this->ownerA, $this->companyA)->getJson('/api/v1/public-api/webhooks/endpoints')->assertOk();
        $this->assertStringNotContainsString($secret, $list->getContent());
        $this->assertArrayNotHasKey('secret', $list->json('data.0'));

        $rot = $this->asOwner($this->ownerA, $this->companyA)->postJson('/api/v1/public-api/webhooks/endpoints/'.$r->json('data.id').'/rotate-secret')->assertOk();
        $this->assertNotSame($secret, $rot->json('secret'));
        $this->assertSame($rot->json('secret'), WebhookEndpoint::first()->secret());
    }

    /** @dataProvider badUrls */
    public function test_endpoint_registration_rejects_ssrf_targets($url)
    {
        Ssrf::$resolver = function ($host) {
            return $host === 'rebind.example.test' ? ['10.0.0.5'] : ['93.184.216.34'];
        };

        $this->asOwner($this->ownerA, $this->companyA)->postJson('/api/v1/public-api/webhooks/endpoints', ['url' => $url, 'events' => ['*']])
            ->assertStatus(422)->assertJsonValidationErrors('url');
        $this->assertSame(0, WebhookEndpoint::count());
    }

    public function badUrls(): array
    {
        return [
            'loopback ip' => ['https://127.0.0.1/hook'], 'metadata' => ['https://169.254.169.254/latest/meta-data'],
            'private ip' => ['https://10.1.2.3/x'], 'private 192' => ['https://192.168.1.1/x'], 'localhost' => ['https://localhost/x'],
            'ipv6 loopback' => ['https://[::1]/x'], 'internal tld' => ['https://db.internal/x'], 'single label' => ['https://intranet/x'],
            'credentials' => ['https://user:pw@hooks.example.test/x'], 'ftp' => ['ftp://hooks.example.test/x'],
            'resolves private' => ['https://rebind.example.test/x'], 'garbage' => ['not a url'],
        ];
    }

    public function test_https_is_mandatory_in_production_only()
    {
        $this->app['env'] = 'production';
        $this->expectExceptionMessage('https_required');
        Ssrf::validate('http://hooks.example.test/x');
    }

    public function test_production_port_restriction()
    {
        $this->app['env'] = 'production';
        $this->expectExceptionMessage('port_not_allowed');
        Ssrf::validate('https://hooks.example.test:6379/x');
    }

    /** @dataProvider ips */
    public function test_ip_classification($ip, $public)
    {
        $this->assertSame($public, Ssrf::isPublicIp($ip), $ip);
    }

    public function ips(): array
    {
        return [
            ['93.184.216.34', true], ['8.8.8.8', true], ['2606:2800:220:1:248:1893:25c8:1946', true],
            ['127.0.0.1', false], ['10.0.0.1', false], ['172.16.5.5', false], ['172.32.0.1', true], ['192.168.0.1', false],
            ['169.254.169.254', false], ['100.64.0.1', false], ['0.0.0.0', false], ['224.0.0.1', false], ['255.255.255.255', false],
            ['198.18.0.1', false], ['::1', false], ['::', false], ['fe80::1', false], ['fc00::1', false], ['::ffff:127.0.0.1', false],
            ['64:ff9b::7f00:1', false], ['2001:db8::1', false], ['garbage', false],
        ];
    }

    // -- emission -------------------------------------------------------------------------------------

    public function test_api_created_customer_enqueues_only_for_subscribed_endpoints_of_the_same_company()
    {
        [$sub] = $this->endpoint($this->companyA, ['customer.created']);
        $this->endpoint($this->companyA, ['invoice.paid']);       // different event
        $this->endpoint($this->companyB, ['customer.created']);   // other tenant

        [$token] = $this->makeKey($this->companyA, ['customers:write']);
        $this->postJson('/api/public/v1/customers', ['name' => 'Hooked', 'email' => 'h@example.test', 'currency_id' => 1], $this->bearer($token))->assertStatus(201);

        $rows = WebhookDelivery::all();
        $this->assertCount(1, $rows);
        $this->assertSame($sub->id, (int) $rows[0]->endpoint_id);
        $this->assertSame('customer.created', $rows[0]->event_type);
        $this->assertSame('pending', $rows[0]->status);
        $this->assertSame($this->companyA->id, (int) $rows[0]->company_id);
    }

    public function test_no_events_when_module_not_licensed_or_endpoint_disabled()
    {
        [$e] = $this->endpoint($this->companyA, ['*']);
        $e->update(['status' => 'disabled']);
        $this->customerFor($this->companyA, 'Quiet One');
        $this->assertSame(0, WebhookDelivery::count());

        $e->update(['status' => 'active']);
        config(['marketplace.grandfathered_company_ids' => []]);
        $this->app->make(\Crater\Support\Modules\EntitlementService::class)->forgetMemo();
        $this->customerFor($this->companyA, 'Quiet Two');
        $this->assertSame(0, WebhookDelivery::count());
    }

    public function test_updates_are_coalesced_while_an_event_is_unsent()
    {
        $this->endpoint($this->companyA, ['*']);
        $c = $this->customerFor($this->companyA, 'Coalesce');
        $c->update(['name' => 'Coalesce 2']);
        $c->update(['name' => 'Coalesce 3']);

        $this->assertSame(['customer.created'], WebhookDelivery::pluck('event_type')->all());

        WebhookDelivery::query()->update(['status' => 'delivered', 'attempts' => 1]);
        $c->update(['name' => 'Coalesce 4']);
        $this->assertSame(['customer.created', 'customer.updated'], WebhookDelivery::orderBy('id')->pluck('event_type')->all());
    }

    public function test_invoice_paid_event()
    {
        $this->endpoint($this->companyA, ['invoice.paid']);
        $customer = $this->customerFor($this->companyA, 'Payer');
        $invoice = Invoice::forceCreate(['invoice_date' => '2026-12-01', 'due_date' => '2026-12-31', 'invoice_number' => 'INV-P-1', 'status' => 'SENT',
            'paid_status' => 'UNPAID', 'sub_total' => 100, 'total' => 100, 'tax' => 0, 'due_amount' => 100, 'discount' => 0, 'discount_val' => 0,
            'discount_type' => 'fixed', 'tax_per_item' => 'NO', 'discount_per_item' => 'NO', 'unique_hash' => 'pp1', 'company_id' => $this->companyA->id,
            'customer_id' => $customer->id, 'currency_id' => 1, 'exchange_rate' => 1]);
        $this->assertSame(0, WebhookDelivery::count()); // created/updated not subscribed

        $invoice->update(['paid_status' => 'PAID', 'due_amount' => 0]);
        $this->assertSame(['invoice.paid'], WebhookDelivery::pluck('event_type')->all());
    }

    // -- delivery -----------------------------------------------------------------------------------

    public function test_drain_delivers_signed_payload_rendered_from_current_state()
    {
        [$e, $secret] = $this->endpoint($this->companyA, ['customer.created']);
        $c = $this->customerFor($this->companyA, 'Original Name');
        $c->update(['name' => 'Renamed Before Send']);

        Http::fake(['hooks.example.test/*' => Http::response('ok', 200)]);
        $out = (new WebhookDispatcher())->drain(30);

        $this->assertSame(1, $out['delivered']);
        $d = WebhookDelivery::first();
        $this->assertSame('delivered', $d->status);
        $this->assertSame(1, (int) $d->attempts);
        $this->assertSame(200, (int) $d->last_status_code);
        $this->assertSame(1, DB::table('public_api_webhook_attempts')->count());

        Http::assertSent(function (ClientRequest $req) use ($secret, $d) {
            $body = $req->body();
            $sig = $req->header('TUCBook-Signature')[0];
            preg_match('/^t=(\d+),v1=([a-f0-9]{64})$/', $sig, $m);
            $expected = hash_hmac('sha256', $m[1].'.'.$body, $secret);
            $json = json_decode($body, true);

            return $req->url() === 'https://hooks.example.test/in'
                && hash_equals($expected, $m[2])
                && $req->header('TUCBook-Event')[0] === 'customer.created'
                && $req->header('TUCBook-Event-Id')[0] === $d->event_id
                && $json['type'] === 'customer.created' && $json['api_version'] === 'v1'
                && $json['data']['object']['name'] === 'Renamed Before Send'
                && ! array_key_exists('password', $json['data']['object']);
        });
    }

    public function test_failures_back_off_exponentially_then_go_dead()
    {
        $this->endpoint($this->companyA, ['*']);
        $this->customerFor($this->companyA, 'Flaky');
        Http::fake(['hooks.example.test/*' => Http::response('boom', 500)]);

        $t = Carbon::parse('2026-12-27 10:00:00');
        Carbon::setTestNow($t);
        $dispatcher = new WebhookDispatcher();
        $waits = [60, 300, 1800, 7200, 21600, 43200, 86400];

        foreach ($waits as $i => $wait) {
            $dispatcher->drain(30);
            $d = WebhookDelivery::first();
            $this->assertSame('pending', $d->status);
            $this->assertSame($i + 1, (int) $d->attempts);
            $this->assertSame(500, (int) $d->last_status_code);
            $this->assertEquals($t->copy()->addSeconds($wait), $d->next_attempt_at, "wait after attempt ".($i + 1));

            // not due yet -> nothing happens
            $before = (int) $d->attempts;
            $dispatcher->drain(30);
            $this->assertSame($before, (int) $d->fresh()->attempts);

            $t = $t->copy()->addSeconds($wait);
            Carbon::setTestNow($t);
        }

        $dispatcher->drain(30); // 8th attempt
        $d = WebhookDelivery::first();
        $this->assertSame('dead', $d->status);
        $this->assertSame(8, (int) $d->attempts);
        $this->assertNull($d->next_attempt_at);
        $this->assertSame(8, DB::table('public_api_webhook_attempts')->count());
        $this->assertSame(8, (int) WebhookEndpoint::first()->consecutive_failures);
    }

    public function test_transport_error_is_retried_and_success_resets_failure_counter()
    {
        [$e] = $this->endpoint($this->companyA, ['*']);
        $this->customerFor($this->companyA, 'Offline');

        $down = true;
        Http::fake(['hooks.example.test/*' => function () use (&$down) {
            if ($down) {
                throw new ConnectionException('cURL error 28: timed out');
            }

            return Http::response('', 204);
        }]);
        (new WebhookDispatcher())->drain(30);
        $d = WebhookDelivery::first();
        $this->assertSame('pending', $d->status);
        $this->assertStringContainsString('transport', $d->last_error);
        $this->assertSame(1, (int) $e->fresh()->consecutive_failures);

        $d->update(['next_attempt_at' => now()->subSecond()]);
        $down = false;
        (new WebhookDispatcher())->drain(30);
        $this->assertSame('delivered', $d->fresh()->status);
        $this->assertSame(0, (int) $e->fresh()->consecutive_failures);
    }

    public function test_endpoint_is_disabled_after_too_many_consecutive_failures()
    {
        config(['public_api.disable_after_failures' => 2]);
        [$e] = $this->endpoint($this->companyA, ['*']);
        $this->customerFor($this->companyA, 'One');
        $this->customerFor($this->companyA, 'Two');
        Http::fake(['hooks.example.test/*' => Http::response('', 503)]);

        (new WebhookDispatcher())->drain(30);

        $this->assertSame('disabled', $e->fresh()->status);
        $this->assertSame('too_many_failures', $e->fresh()->disabled_reason);
    }

    public function test_dns_rebind_between_registration_and_delivery_is_blocked()
    {
        $this->endpoint($this->companyA, ['*'], 'https://rebinder.example.test/in');
        $this->customerFor($this->companyA, 'Rebind');

        Ssrf::$resolver = function ($host) {
            return ['169.254.169.254']; // the name now points at the metadata service
        };
        Http::fake();
        (new WebhookDispatcher())->drain(30);

        Http::assertNothingSent();
        $d = WebhookDelivery::first();
        $this->assertSame('dead', $d->status);
        $this->assertSame('blocked:address_not_allowed', $d->last_error);
    }

    public function test_oversized_payload_is_replaced_by_a_truncated_stub()
    {
        config(['public_api.max_payload_bytes' => 300]);
        $this->endpoint($this->companyA, ['*']);
        $c = $this->customerFor($this->companyA, str_repeat('Long Name ', 40));

        Http::fake(['hooks.example.test/*' => Http::response('', 200)]);
        (new WebhookDispatcher())->drain(30);

        Http::assertSent(function (ClientRequest $req) use ($c) {
            $json = json_decode($req->body(), true);

            return strlen($req->body()) <= 300 && $json['truncated'] === true && $json['data']['object'] === ['id' => $c->id, 'truncated' => true];
        });
    }

    public function test_replay_creates_a_new_delivery_with_the_same_event_id()
    {
        $this->endpoint($this->companyA, ['*']);
        $this->customerFor($this->companyA, 'Replayable');
        Http::fake(['hooks.example.test/*' => Http::response('', 200)]);
        (new WebhookDispatcher())->drain(30);
        $orig = WebhookDelivery::first();

        $r = $this->asOwner($this->ownerA, $this->companyA)->postJson('/api/v1/public-api/webhooks/deliveries/'.$orig->id.'/replay')->assertStatus(202);
        $this->assertSame($orig->event_id, $r->json('data.event_id'));
        $this->assertSame($orig->id, $r->json('data.replay_of'));
        $this->assertSame('pending', $r->json('data.status'));

        (new WebhookDispatcher())->drain(30);
        $this->assertSame(2, WebhookDelivery::where('status', 'delivered')->count());

        // another tenant cannot replay it
        $this->asOwner($this->ownerB, $this->companyB)->postJson('/api/v1/public-api/webhooks/deliveries/'.$orig->id.'/replay')->assertStatus(404);
    }

    public function test_test_ping_and_delivery_log_listing_are_tenant_scoped()
    {
        [$e] = $this->endpoint($this->companyA, ['customer.created']);
        [$eb] = $this->endpoint($this->companyB, ['customer.created']);

        $this->asOwner($this->ownerA, $this->companyA)->postJson('/api/v1/public-api/webhooks/endpoints/'.$e->id.'/test')->assertStatus(202)->assertJsonPath('data.event_type', 'ping');
        $this->asOwner($this->ownerA, $this->companyA)->postJson('/api/v1/public-api/webhooks/endpoints/'.$eb->id.'/test')->assertStatus(404);
        WebhookDispatcher::ping($eb);

        $log = $this->asOwner($this->ownerA, $this->companyA)->getJson('/api/v1/public-api/webhooks/deliveries')->assertOk();
        $this->assertCount(1, $log->json('data'));
        $this->assertSame($e->id, $log->json('data.0.endpoint_id'));

        Http::fake(['hooks.example.test/*' => Http::response('', 200)]);
        (new WebhookDispatcher())->drain(30);
        Http::assertSent(function (ClientRequest $req) {
            return json_decode($req->body(), true)['data']['object'] === ['message' => 'This is a test event from TUC Book.'];
        });
    }

    public function test_scheduler_runner_drains_the_outbox()
    {
        $this->endpoint($this->companyA, ['customer.created']);
        $this->customerFor($this->companyA, 'Via Cron');
        Http::fake(['hooks.example.test/*' => Http::response('', 200)]);

        $result = (new SchedulerRunner())->run(40);

        $this->assertSame('done', $result['status']);
        $this->assertSame(1, $result['tasks']['webhook_deliveries']['delivered']);
        $this->assertSame('delivered', WebhookDelivery::first()->status);
    }
}
