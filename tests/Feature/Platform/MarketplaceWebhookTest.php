<?php

namespace Tests\Feature\Platform;

use Crater\Support\Modules\MarketplaceSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** C5: signed `entitlement.updated` receiver + webhook inbox (sqlite, Http faked). */
class MarketplaceWebhookTest extends TestCase
{
    protected $secret = 'install-secret-for-tests';

    protected function setUp(): void
    {
        parent::setUp();

        config(['marketplace.url' => 'https://tucnow.in', 'marketplace.issuer' => 'https://tucnow.in']);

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
        (include_once base_path('database/migrations/2026_12_24_000000_create_idempotency_and_webhook_inbox_tables.php'));
        (new \CreateIdempotencyAndWebhookInboxTables())->up();

        $s = app(MarketplaceSettings::class);
        $s->set('marketplace_installation_id', '3f1c2d5e-9a47-4c0b-8e51-7b2c0d9f1a66');
        $s->setInstallToken(str_repeat('t', 24));
        $s->setInstallSecret($this->secret);
    }

    protected function signed(array $payload, ?string $id = null, ?int $ts = null, ?string $secret = null): array
    {
        $id = $id ?? 'evt_'.uniqid();
        $ts = $ts ?? time();
        $body = json_encode($payload);
        $mac = base64_encode(hash_hmac('sha256', $id.'.'.$ts.'.'.$body, $secret ?? $this->secret, true));

        return [$body, ['webhook-id' => $id, 'webhook-timestamp' => (string) $ts, 'webhook-signature' => 'v1,'.$mac, 'Content-Type' => 'application/json']];
    }

    protected function hook(array $payload, ?string $id = null, ?int $ts = null, ?string $secret = null)
    {
        [$body, $headers] = $this->signed($payload, $id, $ts, $secret);

        return $this->call('POST', '/api/v1/marketplace/webhook', [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    public function test_valid_event_is_accepted_stored_once_and_triggers_a_licence_pull()
    {
        Http::fake(['*' => Http::response([], 304)]);

        $r = $this->hook(['type' => 'entitlement.updated', 'id' => 'e1'], 'evt_one');
        $r->assertStatus(202);

        $this->assertSame(1, DB::table('webhook_inbox')->count());
        $row = DB::table('webhook_inbox')->first();
        $this->assertSame('evt_one', $row->event_id);
        $this->assertSame('processed', $row->status); // pulled after the response (terminate)
        Http::assertSent(function ($request) {
            return strpos($request->url(), '/entitlements') !== false;
        });
    }

    public function test_replayed_event_id_is_deduplicated_and_does_not_pull_again()
    {
        Http::fake(['*' => Http::response([], 304)]);

        $this->hook(['type' => 'entitlement.updated'], 'evt_dup')->assertStatus(202);
        $this->hook(['type' => 'entitlement.updated'], 'evt_dup')->assertOk()->assertJson(['duplicate' => true]);

        $this->assertSame(1, DB::table('webhook_inbox')->count());
        Http::assertSentCount(1);
    }

    public function test_bad_signature_stale_timestamp_and_missing_secret_are_refused()
    {
        Http::fake();

        $this->hook(['type' => 'entitlement.updated'], 'evt_a', null, 'wrong-secret')->assertStatus(401);
        $this->hook(['type' => 'entitlement.updated'], 'evt_b', time() - 3600)->assertStatus(400);
        $this->hook(['type' => 'entitlement.updated'], 'evt_c', time() + 3600)->assertStatus(400);

        $this->assertSame(0, DB::table('webhook_inbox')->count());
        Http::assertNothingSent();

        $this->call('POST', '/api/v1/marketplace/webhook', [], [], [], [], '{}')->assertStatus(400);

        app(MarketplaceSettings::class)->forget('marketplace_install_secret');
        $this->hook(['type' => 'entitlement.updated'], 'evt_d')->assertStatus(404);
    }

    public function test_unknown_event_types_are_stored_but_ignored()
    {
        Http::fake();

        $this->hook(['type' => 'usage.threshold_reached'], 'evt_u')->assertStatus(202)->assertJson(['ignored' => true]);

        $this->assertSame('ignored', DB::table('webhook_inbox')->value('status'));
        Http::assertNothingSent();
    }

    public function test_signature_helper_accepts_base64_secrets_and_multiple_signatures()
    {
        $c = \Crater\Http\Controllers\V1\Admin\Modules\MarketplaceWebhookController::class;
        $raw = random_bytes(16);
        $secret = 'whsec_'.base64_encode($raw);
        $mac = base64_encode(hash_hmac('sha256', 'i.1.body', $raw, true));

        $this->assertTrue($c::validSignature($secret, 'i', '1', 'body', 'v1,AAAA v1,'.$mac));
        $this->assertFalse($c::validSignature($secret, 'i', '1', 'tampered', 'v1,'.$mac));
    }
}
