<?php

namespace Tests\Feature\Api;

use Crater\Models\User;
use Crater\Services\Push\ExpoPushNotifier;
use Crater\Services\Push\NullPushNotifier;
use Crater\Services\Push\PushNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Push device tokens (register / unregister, tenant scoped, rate limited) and the Expo sender. */
class DeviceTokensPushApiTest extends ApiTestCase
{
    private $a;
    private $ca;
    private $b;
    private $cb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = User::find(1);
        $this->ca = $this->a->companies()->first();
        [$this->b, $this->cb] = $this->makeTenant('Tenant B Co', 'b-owner@example.com');
    }

    private function tok(string $suffix): string
    {
        return 'ExponentPushToken['.str_pad($suffix, 12, 'x').']';
    }

    public function test_guests_are_rejected(): void
    {
        $this->getJson('api/v1/me/devices')->assertStatus(401);
        $this->postJson('api/v1/me/devices', [])->assertStatus(401);
        $this->postJson('api/v1/me/devices/unregister', [])->assertStatus(401);
    }

    public function test_register_validates_input(): void
    {
        $h = $this->actAs($this->a, $this->ca);
        $h->postJson('api/v1/me/devices', [])->assertStatus(422);
        $h->postJson('api/v1/me/devices', ['token' => 'not-an-expo-token', 'platform' => 'ios'])->assertStatus(422);
        $h->postJson('api/v1/me/devices', ['token' => $this->tok('a1'), 'platform' => 'windows'])->assertStatus(422);
        $this->assertSame(0, DB::table('device_tokens')->count());
    }

    public function test_register_is_an_idempotent_upsert_scoped_to_the_active_company(): void
    {
        $r = $this->actAs($this->a, $this->ca)->postJson('api/v1/me/devices', ['token' => $this->tok('a1'), 'platform' => 'ios', 'app_version' => '6.0.3'])
            ->assertStatus(201)->assertJsonPath('data.company_id', $this->ca->id);
        $id = $r->json('data.id');

        $this->actAs($this->a, $this->ca)->postJson('api/v1/me/devices', ['token' => $this->tok('a1'), 'platform' => 'ios', 'app_version' => '6.1.0'])
            ->assertStatus(200)->assertJsonPath('data.id', $id);

        $row = DB::table('device_tokens')->first();
        $this->assertSame(1, DB::table('device_tokens')->count());
        $this->assertSame(['6.1.0', $this->a->id, $this->ca->id], [$row->app_version, (int) $row->user_id, (int) $row->company_id]);
        $this->assertNotNull($row->last_seen);

        $this->actAs($this->a, $this->ca)->getJson('api/v1/me/devices')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonMissing(['token' => $this->tok('a1')]);
    }

    public function test_cross_tenant_denials(): void
    {
        $this->actAs($this->a, $this->ca)->postJson('api/v1/me/devices', ['token' => $this->tok('a1'), 'platform' => 'ios'])->assertStatus(201);

        // registering under a company the user does not belong to is refused by the company middleware
        $this->actingAs($this->b, 'sanctum');
        $this->withHeaders(['company' => $this->ca->id])->postJson('api/v1/me/devices', ['token' => $this->tok('b1'), 'platform' => 'ios'])->assertStatus(403);
        $this->assertSame(0, DB::table('device_tokens')->where('token', $this->tok('b1'))->count());

        // another user can neither list nor remove my token
        $this->actAs($this->b, $this->cb)->getJson('api/v1/me/devices')->assertOk()->assertJsonCount(0, 'data');
        $this->actAs($this->b, $this->cb)->postJson('api/v1/me/devices/unregister', ['token' => $this->tok('a1')])->assertOk()->assertJsonPath('deleted', 0);
        $this->assertSame(1, DB::table('device_tokens')->count());
    }

    public function test_a_token_moves_to_the_new_user_when_the_phone_changes_hands(): void
    {
        $this->actAs($this->a, $this->ca)->postJson('api/v1/me/devices', ['token' => $this->tok('shared'), 'platform' => 'android'])->assertStatus(201);
        $this->actAs($this->b, $this->cb)->postJson('api/v1/me/devices', ['token' => $this->tok('shared'), 'platform' => 'android'])->assertStatus(200);

        $row = DB::table('device_tokens')->first();
        $this->assertSame([1, $this->b->id, $this->cb->id], [DB::table('device_tokens')->count(), (int) $row->user_id, (int) $row->company_id]);
    }

    public function test_unregister_is_idempotent(): void
    {
        $this->actAs($this->a, $this->ca)->postJson('api/v1/me/devices', ['token' => $this->tok('a1'), 'platform' => 'ios'])->assertStatus(201);
        $this->actAs($this->a, $this->ca)->postJson('api/v1/me/devices/unregister', ['token' => $this->tok('a1')])->assertOk()->assertJsonPath('deleted', 1);
        $this->actAs($this->a, $this->ca)->postJson('api/v1/me/devices/unregister', ['token' => $this->tok('a1')])->assertOk()->assertJsonPath('deleted', 0);
        $this->actAs($this->a, $this->ca)->postJson('api/v1/me/devices/unregister', [])->assertStatus(422);
    }

    public function test_a_user_keeps_at_most_the_configured_number_of_devices(): void
    {
        config(['mobile.push.max_devices_per_user' => 3]);
        foreach (range(1, 5) as $i) {
            $this->actAs($this->a, $this->ca)->postJson('api/v1/me/devices', ['token' => $this->tok('d'.$i), 'platform' => 'ios'])->assertSuccessful();
        }
        $this->assertSame(3, DB::table('device_tokens')->where('user_id', $this->a->id)->count());
    }

    public function test_registration_is_rate_limited(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->actAs($this->a, $this->ca)->postJson('api/v1/me/devices', ['token' => $this->tok('r'.$i), 'platform' => 'ios'])->assertSuccessful();
        }
        $this->actAs($this->a, $this->ca)->postJson('api/v1/me/devices', ['token' => $this->tok('r31'), 'platform' => 'ios'])->assertStatus(429);
    }

    // ------------------------------------------------------------------ the sender

    public function test_push_is_disabled_unless_push_enabled_is_true(): void
    {
        $this->assertFalse(config('mobile.push.enabled'));
        $this->assertInstanceOf(NullPushNotifier::class, app(PushNotifier::class));

        Http::fake();
        $out = app(PushNotifier::class)->notifyUsers($this->ca->id, [$this->a->id], 'T', 'B');
        $this->assertSame(0, $out['sent']);
        Http::assertNothingSent();

        config(['mobile.push.enabled' => true]);
        $this->assertInstanceOf(ExpoPushNotifier::class, app(PushNotifier::class));
    }

    public function test_expo_sender_batches_by_100_and_only_addresses_company_members(): void
    {
        config(['mobile.push.enabled' => true, 'mobile.push.access_token' => 'expo-secret-token']);
        $now = now();
        $rows = [];
        for ($i = 0; $i < 250; $i++) {
            $rows[] = ['user_id' => $this->a->id, 'platform' => 'ios', 'token' => $this->tok('m'.str_pad((string) $i, 4, '0', STR_PAD_LEFT)), 'created_at' => $now, 'updated_at' => $now];
        }
        DB::table('device_tokens')->insert($rows);
        DB::table('device_tokens')->insert(['user_id' => $this->b->id, 'platform' => 'ios', 'token' => $this->tok('tenantB'), 'created_at' => $now, 'updated_at' => $now]);

        Http::fake(function ($request) {
            return Http::response(['data' => array_map(function ($m) {
                return ['status' => 'ok', 'id' => 'tkt-'.md5($m['to'])];
            }, $request->data())]);
        });

        // tenant B's user is not a member of company A: skipped, and A's own devices are all addressed
        $out = app(PushNotifier::class)->notifyUsers($this->ca->id, [$this->a->id, $this->b->id], 'Hello', 'World', ['type' => 'x']);

        $this->assertSame(250, $out['sent']);
        $this->assertSame(1, $out['skipped']);
        Http::assertSentCount(3);
        $sizes = [];
        Http::assertSent(function ($request) use (&$sizes) {
            $sizes[] = count($request->data());

            return $request->hasHeader('Authorization', 'Bearer expo-secret-token') && $request->data()[0]['data']['company_id'] === $this->ca->id;
        });
        sort($sizes);
        $this->assertSame([50, 100, 100], $sizes);
        $this->assertSame(250, DB::table('push_tickets')->count());
    }

    public function test_dead_tokens_are_removed_from_tickets_and_from_receipts(): void
    {
        config(['mobile.push.enabled' => true]);
        $now = now();
        foreach (['good', 'dead', 'late'] as $s) {
            DB::table('device_tokens')->insert(['user_id' => $this->a->id, 'platform' => 'ios', 'token' => $this->tok($s), 'created_at' => $now, 'updated_at' => $now]);
        }
        Http::fake(['exp.host/--/api/v2/push/send' => Http::response(['data' => [
            ['status' => 'ok', 'id' => 'T-good'],
            ['status' => 'error', 'message' => 'gone', 'details' => ['error' => 'DeviceNotRegistered']],
            ['status' => 'ok', 'id' => 'T-late'],
        ]])]);

        $out = app(PushNotifier::class)->notifyUsers($this->ca->id, [$this->a->id], 'T', 'B');
        $this->assertSame([2, 1, 1], [$out['sent'], $out['failed'], $out['removed']]);
        $this->assertSame(0, DB::table('device_tokens')->where('token', $this->tok('dead'))->count());

        // receipts: too young -> not read; after 15 minutes -> DeviceNotRegistered removes the token
        Http::fake(['exp.host/--/api/v2/push/getReceipts' => Http::response(['data' => [
            'T-good' => ['status' => 'ok'],
            'T-late' => ['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']],
        ]])]);
        $this->assertSame(['checked' => 0, 'removed' => 0], app(PushNotifier::class)->processReceipts());

        DB::table('push_tickets')->update(['created_at' => now()->subMinutes(20)]);
        $this->assertSame(['checked' => 2, 'removed' => 1], app(PushNotifier::class)->processReceipts());
        $this->assertSame(0, DB::table('device_tokens')->where('token', $this->tok('late'))->count());
        $this->assertSame(1, DB::table('device_tokens')->where('token', $this->tok('good'))->count());
        $this->assertSame(0, DB::table('push_tickets')->count());
    }

    public function test_an_expo_outage_never_throws(): void
    {
        config(['mobile.push.enabled' => true]);
        DB::table('device_tokens')->insert(['user_id' => $this->a->id, 'platform' => 'ios', 'token' => $this->tok('x1'), 'created_at' => now(), 'updated_at' => now()]);
        Http::fake(['exp.host/*' => Http::response('boom', 500)]);

        $out = app(PushNotifier::class)->notifyUsers($this->ca->id, [$this->a->id], 'T', 'B');

        $this->assertSame([0, 1], [$out['sent'], $out['failed']]);
        $this->assertSame(1, DB::table('device_tokens')->count());
    }
}
