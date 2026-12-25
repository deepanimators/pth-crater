<?php

namespace Tests\Feature\PublicApi;

use Illuminate\Support\Facades\DB;
use Tests\Support\PublicApiTestCase;

/** Public API v1: auth, scopes, rate limit, tenant isolation, pagination, writes, idempotency, error envelope. */
class PublicApiV1Test extends PublicApiTestCase
{
    public function test_missing_or_bad_key_is_401_with_envelope()
    {
        $r = $this->getJson('/api/public/v1/customers');
        $r->assertStatus(401)->assertJsonPath('error.code', 'invalid_api_key');
        $this->assertNotEmpty($r->json('error.request_id'));
        $this->assertNotEmpty($r->headers->get('X-Request-Id'));

        $this->getJson('/api/public/v1/customers', $this->bearer('tbk_abcdefgh_'.str_repeat('x', 40)))->assertStatus(401);
        $this->getJson('/api/public/v1/customers', $this->bearer('garbage'))->assertStatus(401);
    }

    public function test_wrong_secret_with_valid_prefix_is_rejected()
    {
        [$token] = $this->makeKey($this->companyA, ['customers:read']);
        $forged = substr($token, 0, 13).str_repeat('z', 40);

        $this->getJson('/api/public/v1/customers', $this->bearer($forged))->assertStatus(401);
        $this->getJson('/api/public/v1/customers', $this->bearer($token))->assertOk();
    }

    public function test_revoked_and_expired_keys_are_rejected()
    {
        [$t1, $k1] = $this->makeKey($this->companyA, ['customers:read']);
        [$t2] = $this->makeKey($this->companyA, ['customers:read'], ['expires_at' => now()->subMinute()]);

        $k1->update(['revoked_at' => now()]);

        $this->getJson('/api/public/v1/customers', $this->bearer($t1))->assertStatus(401)->assertJsonPath('error.code', 'api_key_revoked');
        $this->getJson('/api/public/v1/customers', $this->bearer($t2))->assertStatus(401)->assertJsonPath('error.code', 'api_key_expired');
    }

    public function test_scopes_are_enforced_and_last_used_is_recorded()
    {
        [$token, $key] = $this->makeKey($this->companyA, ['customers:read']);

        $this->getJson('/api/public/v1/customers', $this->bearer($token))->assertOk();
        $this->getJson('/api/public/v1/invoices', $this->bearer($token))->assertStatus(403)
            ->assertJsonPath('error.code', 'insufficient_scope')->assertJsonPath('error.details.required_scope', 'invoices:read');
        $this->postJson('/api/public/v1/customers', ['name' => 'X'], $this->bearer($token))->assertStatus(403);

        $this->assertNotNull($key->fresh()->last_used_at);
    }

    public function test_token_is_stored_only_as_a_hash()
    {
        [$token, $key] = $this->makeKey($this->companyA, ['customers:read']);

        $this->assertSame(hash('sha256', $token), $key->key_hash);
        $this->assertStringNotContainsString($token, json_encode(DB::table('public_api_keys')->get()));
        $this->assertArrayNotHasKey('key_hash', $key->toArray());
    }

    public function test_per_key_rate_limit_returns_429_with_headers()
    {
        [$token] = $this->makeKey($this->companyA, ['customers:read'], ['rate_limit_per_minute' => 3]);

        for ($i = 0; $i < 3; $i++) {
            $r = $this->getJson('/api/public/v1/customers', $this->bearer($token))->assertOk();
        }
        $this->assertSame('3', $r->headers->get('X-RateLimit-Limit'));
        $this->assertSame('0', $r->headers->get('X-RateLimit-Remaining'));

        $this->getJson('/api/public/v1/customers', $this->bearer($token))->assertStatus(429)
            ->assertJsonPath('error.code', 'rate_limited')->assertHeader('Retry-After');
    }

    public function test_tenant_isolation_key_of_a_never_sees_b()
    {
        $a = $this->customerFor($this->companyA, 'Alpha One');
        $b = $this->customerFor($this->companyB, 'Bravo One');
        $this->invoiceFor($this->companyA, $a, 'INV-A-1');
        $invB = $this->invoiceFor($this->companyB, $b, 'INV-B-1');

        [$token] = $this->makeKey($this->companyA, $this->allReadScopes());
        $h = $this->bearer($token);

        $list = $this->getJson('/api/public/v1/customers', $h)->assertOk();
        $this->assertSame([$a->id], array_column($list->json('data'), 'id'));
        $this->assertStringNotContainsString('Bravo', $list->getContent());

        $this->getJson('/api/public/v1/customers/'.$b->id, $h)->assertStatus(404)->assertJsonPath('error.code', 'not_found');
        $this->getJson('/api/public/v1/invoices/'.$invB, $h)->assertStatus(404);

        // filtering by the other tenant's id yields nothing, not their data
        $this->getJson('/api/public/v1/invoices?customer_id='.$b->id, $h)->assertOk()->assertJsonCount(0, 'data');
        $inv = $this->getJson('/api/public/v1/invoices', $h)->assertOk();
        $this->assertStringNotContainsString('INV-B-1', $inv->getContent());

        // writes cannot touch B either
        [$wt] = $this->makeKey($this->companyA, ['customers:write']);
        $this->putJson('/api/public/v1/customers/'.$b->id, ['name' => 'Hijack'], $this->bearer($wt))->assertStatus(404);
        $this->assertSame('Bravo One', DB::table('customers')->where('id', $b->id)->value('name'));
    }

    public function test_cursor_pagination_walks_every_row_once()
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->customerFor($this->companyA, "Cust $i");
        }
        [$token] = $this->makeKey($this->companyA, ['customers:read']);
        $h = $this->bearer($token);

        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $r = $this->getJson('/api/public/v1/customers?limit=2'.($cursor ? '&cursor='.$cursor : ''), $h)->assertOk();
            $seen = array_merge($seen, array_column($r->json('data'), 'id'));
            $cursor = $r->json('next_cursor');
            $pages++;
            $this->assertSame($cursor !== null, $r->json('has_more'));
        } while ($cursor && $pages < 10);

        $this->assertSame(3, $pages);
        $this->assertCount(5, array_unique($seen));

        $this->getJson('/api/public/v1/customers?cursor=not-a-cursor', $h)->assertStatus(422)->assertJsonPath('error.code', 'invalid_cursor');
        $this->getJson('/api/public/v1/customers?limit=0', $h)->assertStatus(422)->assertJsonPath('error.code', 'invalid_limit');
        $this->getJson('/api/public/v1/customers?limit=101', $h)->assertStatus(422);
    }

    public function test_create_and_update_customer_item_expense()
    {
        [$token] = $this->makeKey($this->companyA, ['customers:write', 'items:write', 'expenses:write', 'customers:read']);
        $h = $this->bearer($token);

        $r = $this->postJson('/api/public/v1/customers', ['name' => 'Acme Ltd', 'email' => 'acme@example.test', 'currency_id' => 1], $h)->assertStatus(201);
        $id = $r->json('data.id');
        $this->assertSame($this->companyA->id, (int) DB::table('customers')->where('id', $id)->value('company_id'));
        $this->assertSame($this->ownerA->id, (int) DB::table('customers')->where('id', $id)->value('creator_id'));

        $this->putJson('/api/public/v1/customers/'.$id, ['name' => 'Acme Renamed', 'email' => 'acme@example.test', 'currency_id' => 1], $h)
            ->assertOk()->assertJsonPath('data.name', 'Acme Renamed');

        // duplicate e-mail inside the same company is a 422 envelope
        $this->postJson('/api/public/v1/customers', ['name' => 'Dup', 'email' => 'acme@example.test', 'currency_id' => 1], $h)
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['details' => ['email']]]);

        $item = $this->postJson('/api/public/v1/items', ['name' => 'Widget', 'price' => 2500], $h)->assertStatus(201);
        $this->assertSame(2500, $item->json('data.price'));
        $this->putJson('/api/public/v1/items/'.$item->json('data.id'), ['name' => 'Widget 2', 'price' => 3000], $h)->assertOk()->assertJsonPath('data.price', 3000);

        DB::table('expense_categories')->insert(['name' => 'Travel', 'company_id' => $this->companyA->id, 'created_at' => now(), 'updated_at' => now()]);
        $catId = (int) DB::table('expense_categories')->value('id');
        $this->postJson('/api/public/v1/expenses', ['expense_date' => '2026-12-02', 'expense_category_id' => $catId, 'amount' => 4200, 'currency_id' => 1], $h)
            ->assertStatus(201)->assertJsonPath('data.amount', 4200);

        $this->postJson('/api/public/v1/expenses', [], $h)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    }

    public function test_idempotency_key_replays_and_rejects_changed_body()
    {
        [$token] = $this->makeKey($this->companyA, ['customers:write']);
        $h = $this->bearer($token) + ['Idempotency-Key' => 'order-0001-abcdef'];
        $body = ['name' => 'Once Only', 'email' => 'once@example.test', 'currency_id' => 1];

        $first = $this->postJson('/api/public/v1/customers', $body, $h)->assertStatus(201);
        $second = $this->postJson('/api/public/v1/customers', $body, $h)->assertStatus(201)->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, DB::table('customers')->where('name', 'Once Only')->count());

        $this->postJson('/api/public/v1/customers', ['name' => 'Changed'] + $body, $h)
            ->assertStatus(422)->assertJsonPath('error.code', 'idempotency_key_reused');

        $this->postJson('/api/public/v1/customers', $body, $this->bearer($token) + ['Idempotency-Key' => 'short'])
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid_idempotency_key');
    }

    public function test_idempotency_keys_do_not_collide_across_tenants()
    {
        [$ta] = $this->makeKey($this->companyA, ['customers:write']);
        [$tb] = $this->makeKey($this->companyB, ['customers:write']);
        $key = ['Idempotency-Key' => 'shared-key-123456'];
        $body = ['name' => 'Same', 'email' => 'same@example.test', 'currency_id' => 1];

        $this->postJson('/api/public/v1/customers', $body, $this->bearer($ta) + $key)->assertStatus(201);
        $this->postJson('/api/public/v1/customers', $body, $this->bearer($tb) + $key)->assertStatus(201)->assertHeaderMissing('Idempotent-Replayed');
        $this->assertSame(2, DB::table('customers')->where('name', 'Same')->count());
    }

    public function test_module_licence_is_enforced_in_the_public_envelope()
    {
        [$token] = $this->makeKey($this->companyA, ['customers:read']);
        config(['marketplace.grandfathered_company_ids' => []]);
        $this->app->make(\Crater\Support\Modules\EntitlementService::class)->forgetMemo();

        $this->getJson('/api/public/v1/customers', $this->bearer($token))->assertStatus(402)
            ->assertJsonPath('error.code', 'module_not_licensed')->assertJsonPath('error.details.module', 'public-api');
    }

    public function test_unknown_public_route_is_a_json_404()
    {
        $this->getJson('/api/public/v1/nope')->assertStatus(404)->assertJsonPath('error.code', 'not_found');
        $this->getJson('/api/public/v2/customers')->assertStatus(404)->assertJsonPath('error.code', 'not_found');
    }
}
