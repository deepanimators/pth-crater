<?php

namespace Tests\Unit\Modules\Enterprise;

use Crater\Services\Accounting\LedgerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Modules\PaymentLinks\Gateways\FakeGateway;
use Modules\PaymentLinks\Gateways\PaymentGateway;
use Modules\PaymentLinks\Gateways\RazorpayGateway;
use Modules\PaymentLinks\Services\CredentialStore;
use Modules\PaymentLinks\Services\PaymentLinkException;
use Modules\PaymentLinks\Services\PaymentLinkService;
use Modules\PaymentLinks\Services\PaymentRecorder;

/** Records a payment the way the real recorder's result looks (invoice due, payment row, Dr bank / Cr AR) without the full invoice stack. */
class FakeRecorder implements PaymentRecorder
{
    public $calls = 0;

    public function record(int $companyId, int $invoiceId, int $amount, string $reference): int
    {
        $this->calls++;
        $id = DB::table('recorded_payments')->insertGetId(['company_id' => $companyId, 'invoice_id' => $invoiceId, 'amount' => $amount, 'reference' => $reference]);
        DB::table('invoices')->where('company_id', $companyId)->where('id', $invoiceId)->decrement('due_amount', min($amount, (int) DB::table('invoices')->where('id', $invoiceId)->value('due_amount')));
        app(LedgerService::class)->post($companyId, ['date' => '2026-05-01', 'source_type' => 'payment', 'source_id' => $id, 'lines' => [
            ['account_code' => '1110', 'debit' => $amount], ['account_code' => '1200', 'credit' => $amount],
        ]]);

        return $id;
    }
}

class PaymentLinksTest extends EnterpriseTestCase
{
    protected $gateway;
    protected $recorder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateModule('PaymentLinks', '2026_12_27_100000_create_payment_links_tables.php', \CreatePaymentLinksTables::class);
        require_once base_path('database/migrations/2026_12_24_000000_create_idempotency_and_webhook_inbox_tables.php');
        (new \CreateIdempotencyAndWebhookInboxTables())->up();

        Schema::create('invoices', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->string('invoice_number');
            $t->integer('customer_id')->nullable();
            $t->string('status')->default('SENT');
            $t->string('paid_status')->default('UNPAID');
            $t->bigInteger('total')->default(0);
            $t->bigInteger('due_amount')->default(0);
            $t->integer('currency_id')->nullable();
            $t->decimal('exchange_rate', 15, 6)->default(1);
            $t->integer('creator_id')->nullable();
            $t->timestamps();
        });
        Schema::create('recorded_payments', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->integer('invoice_id');
            $t->bigInteger('amount');
            $t->string('reference');
        });

        $this->gateway = new FakeGateway();
        $this->recorder = new FakeRecorder();
        $this->app->instance(PaymentGateway::class, $this->gateway);
        $this->app->instance(PaymentRecorder::class, $this->recorder);
        $this->app->forgetInstance(PaymentLinkService::class);

        foreach ([1, 2] as $c) {
            DB::table('customers')->insert(['id' => $c, 'company_id' => $c, 'name' => "Customer $c", 'email' => "c$c@example.test", 'phone' => '9999900000', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('invoices')->insert(['id' => $c, 'company_id' => $c, 'invoice_number' => "INV-00000$c", 'customer_id' => $c, 'total' => 100000, 'due_amount' => 100000, 'created_at' => now(), 'updated_at' => now()]);
            app(CredentialStore::class)->save($c, ['key_id' => "rzp_test_key$c", 'key_secret' => "secret-$c", 'webhook_secret' => "whsec-$c"]);
        }
    }

    protected function link(int $company = 1, ?int $amount = null): array
    {
        return app(PaymentLinkService::class)->createForInvoice($company, $company, $company, $amount);
    }

    protected function key(int $company): string
    {
        return DB::table('payment_gateway_credentials')->where('company_id', $company)->value('webhook_key');
    }

    protected function paidEvent(string $linkId, string $payId, int $amount, string $event = 'payment_link.paid'): array
    {
        return ['event' => $event, 'payload' => [
            'payment_link' => ['entity' => ['id' => $linkId, 'amount' => $amount, 'status' => 'paid']],
            'payment' => ['entity' => ['id' => $payId, 'amount' => $amount, 'status' => 'captured', 'method' => 'upi']],
        ]];
    }

    /** POST a signed webhook to a company's endpoint. */
    protected function deliver(int $company, array $event, ?string $eventId = null, ?string $secret = null, ?string $key = null)
    {
        Route::middleware('api')->prefix('api/v1')->group(base_path('Modules/PaymentLinks/routes_public.php'));
        $body = json_encode($event);
        $headers = ['X-Razorpay-Signature' => FakeGateway::sign($body, $secret ?? "whsec-$company"), 'X-Razorpay-Event-Id' => $eventId ?? 'evt_'.md5($body), 'Content-Type' => 'application/json'];

        return $this->call('POST', '/api/v1/webhooks/payment-links/'.($key ?? $this->key($company)), [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    public function test_credentials_are_encrypted_at_rest_and_never_exposed()
    {
        $raw = json_encode(DB::table('payment_gateway_credentials')->where('company_id', 1)->first());
        foreach (['rzp_test_key1', 'secret-1', 'whsec-1'] as $plain) {
            $this->assertStringNotContainsString($plain, $raw);
        }
        $this->assertSame('secret-1', app(CredentialStore::class)->get(1)['key_secret']);

        $described = json_encode(app(CredentialStore::class)->describe(1));
        $this->assertStringNotContainsString('secret', $described);
        $this->assertSame('…key1', json_decode($described, true)['key_id_hint']);

        // company 2's credentials are separate
        $this->assertSame('secret-2', app(CredentialStore::class)->get(2)['key_secret']);
        $this->assertNull(app(CredentialStore::class)->get(3));
    }

    public function test_link_creation_uses_minor_units_and_validates_the_invoice()
    {
        $link = $this->link(1, 40000);
        $call = $this->gateway->calls[0];
        $this->assertSame(40000, $call['params']['amount']);
        $this->assertSame('INR', $call['params']['currency']);
        $this->assertSame('rzp_test_key1', $call['credentials']['key_id']);
        $this->assertSame('Customer 1', $call['params']['customer']['name']);
        $this->assertSame('created', $link['status']);
        $this->assertStringContainsString('signature=', $link['pay_url']);

        foreach ([[50, 'between'], [100001, 'between']] as [$amount, $msg]) {
            try {
                $this->link(1, $amount);
                $this->fail('amount not validated');
            } catch (PaymentLinkException $e) {
                $this->assertStringContainsString($msg, $e->getMessage());
            }
        }

        DB::table('invoices')->where('id', 1)->update(['status' => 'DRAFT']);
        $this->expectException(PaymentLinkException::class);
        $this->link(1);
    }

    public function test_gateway_failure_leaves_no_link_behind_and_foreign_invoice_is_not_found()
    {
        $this->gateway->failNext = true;
        try {
            $this->link(1);
            $this->fail('expected failure');
        } catch (PaymentLinkException $e) {
            $this->assertSame(502, $e->getCode());
        }
        $this->assertSame(0, DB::table('payment_links')->count());

        try {
            app(PaymentLinkService::class)->createForInvoice(1, 2, 1);   // invoice 2 belongs to company 2
            $this->fail('cross-tenant invoice accepted');
        } catch (PaymentLinkException $e) {
            $this->assertSame(404, $e->getCode());
        }
    }

    public function test_webhook_signature_is_verified_with_the_companys_own_secret()
    {
        $link = $this->link(1);
        $remote = DB::table('payment_links')->where('id', $link['id'])->value('gateway_link_id');
        $event = $this->paidEvent($remote, 'pay_1', 100000);

        $this->deliver(1, $event, 'e1', 'wrong-secret')->assertStatus(401);
        $this->deliver(1, $event, 'e1', 'whsec-2')->assertStatus(401);                  // another tenant's secret
        $this->deliver(1, $event, 'e1', null, 'does-not-exist')->assertStatus(404);
        $this->assertSame(0, DB::table('webhook_inbox')->count());
        $this->assertSame(0, $this->recorder->calls);

        $this->assertTrue((new RazorpayGateway())->verifySignature('{"a":1}', hash_hmac('sha256', '{"a":1}', 's'), 's'));
        $this->assertFalse((new RazorpayGateway())->verifySignature('{"a":1}', null, 's'));
        $this->assertFalse((new RazorpayGateway())->verifySignature('{"a":2}', hash_hmac('sha256', '{"a":1}', 's'), 's'));
    }

    public function test_paid_webhook_reconciles_once_and_posts_a_balanced_entry()
    {
        $link = $this->link(1);
        $remote = DB::table('payment_links')->where('id', $link['id'])->value('gateway_link_id');
        $event = $this->paidEvent($remote, 'pay_1', 100000);

        $this->deliver(1, $event, 'evt_a')->assertOk()->assertJsonPath('status', 'processed');
        $this->assertSame(1, $this->recorder->calls);
        $this->assertSame(0, (int) DB::table('invoices')->where('id', 1)->value('due_amount'));
        $this->assertSame('paid', DB::table('payment_links')->where('id', $link['id'])->value('status'));
        [$d, $c] = $this->balanceOf(1);
        $this->assertSame([100000, 100000], [$d, $c]);

        // redelivery of the same event, and a new event id for the same gateway payment: still one payment
        $this->deliver(1, $event, 'evt_a')->assertOk()->assertJsonPath('status', 'duplicate');
        $this->deliver(1, $event, 'evt_b')->assertOk()->assertJsonPath('status', 'ignored');
        $this->assertSame(1, $this->recorder->calls);
        $this->assertSame(1, DB::table('payment_link_payments')->count());
        $this->assertSame(1, DB::table('journal_entries')->count());
    }

    public function test_partial_payments_then_full_and_refund_status()
    {
        $link = $this->link(1, 100000);
        $remote = DB::table('payment_links')->where('id', $link['id'])->value('gateway_link_id');

        $this->deliver(1, $this->paidEvent($remote, 'pay_1', 40000, 'payment_link.partially_paid'), 'e1')->assertJsonPath('status', 'processed');
        $row = DB::table('payment_links')->where('id', $link['id'])->first();
        $this->assertSame(['partially_paid', 40000], [$row->status, (int) $row->amount_paid]);
        $this->assertSame(60000, (int) DB::table('invoices')->where('id', 1)->value('due_amount'));

        $this->deliver(1, $this->paidEvent($remote, 'pay_2', 60000), 'e2')->assertJsonPath('status', 'processed');
        $row = DB::table('payment_links')->where('id', $link['id'])->first();
        $this->assertSame(['paid', 100000], [$row->status, (int) $row->amount_paid]);
        $this->assertSame(2, DB::table('payment_link_payments')->count());

        $refund = function (string $rid, int $amount) {
            return ['event' => 'refund.processed', 'payload' => ['refund' => ['entity' => ['id' => $rid, 'payment_id' => 'pay_1', 'amount' => $amount, 'status' => 'processed']]]];
        };
        $this->deliver(1, $refund('rfnd_1', 10000), 'e3')->assertJsonPath('status', 'processed');
        $p1 = DB::table('payment_link_payments')->where('gateway_payment_id', 'pay_1')->first();
        $this->assertSame(['partially_refunded', 10000], [$p1->status, (int) $p1->refunded_amount]);

        $this->deliver(1, $refund('rfnd_1', 10000), 'e4')->assertJsonPath('status', 'ignored');   // same refund id again
        $this->deliver(1, $refund('rfnd_2', 30000), 'e5')->assertJsonPath('status', 'processed');
        $p1 = DB::table('payment_link_payments')->where('gateway_payment_id', 'pay_1')->first();
        $this->assertSame(['refunded', 40000], [$p1->status, (int) $p1->refunded_amount]);
        $this->assertSame(40000, (int) DB::table('payment_links')->where('id', $link['id'])->value('amount_refunded'));
    }

    public function test_refund_posts_a_ledger_entry_and_zero_refund_reverses_it()
    {
        $link = $this->link(1, 100000);
        $remote = DB::table('payment_links')->where('id', $link['id'])->value('gateway_link_id');
        $this->deliver(1, $this->paidEvent($remote, 'pay_1', 100000), 'e1')->assertJsonPath('status', 'processed');
        $this->assertSame([100000, 100000], $this->balanceOf(1));

        $refund = ['event' => 'refund.processed', 'payload' => ['refund' => ['entity' => ['id' => 'rfnd_1', 'payment_id' => 'pay_1', 'amount' => 25000, 'status' => 'processed']]]];
        $this->deliver(1, $refund, 'e2')->assertJsonPath('status', 'processed');

        $ledger = app(LedgerService::class);
        $row = DB::table('payment_link_payments')->where('gateway_payment_id', 'pay_1')->first();
        $live = $ledger->liveEntries(1, 'payment_link_refund', (int) $row->id);
        $this->assertCount(1, $live);
        $byCode = function ($entry) {
            return DB::table('journal_lines')->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
                ->where('journal_entry_id', $entry->id)->selectRaw('accounts.code as code, journal_lines.debit - journal_lines.credit as net')->pluck('net', 'code')->all();
        };
        $this->assertEquals(['1200' => 25000, '1110' => -25000], $byCode($live->first()));

        // a second refund re-posts the cumulative amount (old entry neutralised by a reversal, one live entry remains)
        $refund['payload']['refund']['entity'] = ['id' => 'rfnd_2', 'payment_id' => 'pay_1', 'amount' => 25000, 'status' => 'processed'];
        $this->deliver(1, $refund, 'e3')->assertJsonPath('status', 'processed');
        $live = $ledger->liveEntries(1, 'payment_link_refund', (int) $row->id);
        $this->assertCount(1, $live);
        $this->assertEquals(['1200' => 50000, '1110' => -50000], $byCode($live->first()));

        // refund withdrawn: ledger reversed, nothing live
        DB::table('payment_link_payments')->where('id', $row->id)->update(['refunded_amount' => 0]);
        app(\Modules\PaymentLinks\Services\WebhookProcessor::class)->syncRefundLedger(1, (int) $row->id);
        $this->assertCount(0, $ledger->liveEntries(1, 'payment_link_refund', (int) $row->id));
    }

    public function test_failed_processing_is_retried_by_the_provider_without_double_posting()
    {
        $link = $this->link(1);
        $remote = DB::table('payment_links')->where('id', $link['id'])->value('gateway_link_id');
        $event = $this->paidEvent($remote, 'pay_x', 100000);

        // first delivery: the books are unavailable -> 500, nothing persisted but a failed inbox row
        DB::table('accounts')->where('company_id', 1)->where('code', '1110')->update(['is_active' => false]);
        $this->deliver(1, $event, 'evt_r')->assertStatus(500);
        $this->assertSame(0, DB::table('payment_link_payments')->count());
        $this->assertSame(0, DB::table('recorded_payments')->count());
        $this->assertSame('failed', DB::table('webhook_inbox')->value('status'));

        DB::table('accounts')->where('company_id', 1)->where('code', '1110')->update(['is_active' => true]);
        $this->deliver(1, $event, 'evt_r')->assertOk()->assertJsonPath('status', 'processed');
        $this->assertSame(1, DB::table('recorded_payments')->count());
    }

    public function test_cross_tenant_events_never_touch_another_company()
    {
        $link1 = $this->link(1);
        $remote1 = DB::table('payment_links')->where('id', $link1['id'])->value('gateway_link_id');

        // company 2's endpoint, validly signed with company 2's secret, referencing company 1's link id
        $this->deliver(2, $this->paidEvent($remote1, 'pay_evil', 100000), 'evil')->assertOk()->assertJsonPath('status', 'ignored');
        $this->assertSame(0, DB::table('payment_link_payments')->count());
        $this->assertSame(100000, (int) DB::table('invoices')->where('id', 1)->value('due_amount'));
        $this->assertSame('created', DB::table('payment_links')->where('id', $link1['id'])->value('status'));

        // service lookups are company bound too
        $this->expectException(PaymentLinkException::class);
        app(PaymentLinkService::class)->cancel(2, $link1['id']);
    }

    public function test_public_pay_page_is_signed_company_bound_and_escaped()
    {
        Route::middleware('api')->prefix('api/v1')->group(base_path('Modules/PaymentLinks/routes_public.php'));
        DB::table('companies')->where('id', 1)->update(['name' => 'Acme <script>alert(1)</script> Ltd']);
        $link = $this->link(1, 25000);

        $res = $this->get($link['pay_url'])->assertOk();
        $html = $res->getContent();
        $this->assertStringContainsString('INV-000001', $html);
        $this->assertStringContainsString('250.00', $html);
        $this->assertStringContainsString('https://fake-gateway.test/', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('INV-000002', $html);

        $token = DB::table('payment_links')->where('id', $link['id'])->value('token');
        $this->get('/api/v1/pay/'.$token)->assertStatus(403);                                    // unsigned
        $this->get(str_replace('signature=', 'signature=x', $link['pay_url']))->assertStatus(403); // tampered

        // a link of an unlicensed company (3) is not served even with a valid signature
        DB::table('payment_links')->insert(['company_id' => 3, 'invoice_id' => 1, 'gateway_link_id' => 'plink_c3', 'short_url' => 'https://x.test/c3', 'token' => 'tok-c3', 'amount' => 100, 'created_at' => now(), 'updated_at' => now()]);
        $this->get(app(PaymentLinkService::class)->signedUrl('tok-c3'))->assertStatus(404);
    }

    public function test_razorpay_adapter_posts_to_the_fixed_api_with_basic_auth_and_never_hits_the_network_in_tests()
    {
        // every URL is faked (catch-all last): nothing can reach the network
        Http::fake(['api.razorpay.com/*' => Http::response(['id' => 'plink_abc', 'short_url' => 'https://rzp.io/i/abc', 'status' => 'created'], 200), '*' => Http::response('blocked', 500)]);

        $out = (new RazorpayGateway())->createLink(['key_id' => 'k', 'key_secret' => 's'], [
            'amount' => 12345, 'currency' => 'INR', 'reference_id' => 'r1', 'description' => 'd', 'accept_partial' => true,
            'customer' => ['name' => 'N', 'email' => null], 'expire_by' => 2000000000, 'callback_url' => null, 'notes' => [],
        ]);

        $this->assertSame('plink_abc', $out['id']);
        Http::assertSent(function ($request) {
            return $request->url() === 'https://api.razorpay.com/v1/payment_links'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('k:s'))
                && $request['amount'] === 12345 && $request['accept_partial'] === true && ! isset($request['customer']['email']);
        });
    }

    public function test_admin_endpoints_are_gated_company_bound_and_secrets_write_only()
    {
        Route::middleware('api')->prefix('api/v1')->group(base_path('Modules/PaymentLinks/routes.php'));

        $this->asOwner(1)->putJson('/api/v1/payment-links/settings', ['key_id' => 'rzp_live_ABCD', 'key_secret' => 'topsecret', 'webhook_secret' => 'hook'])
            ->assertOk()->assertJsonPath('configured', true)->assertJsonMissingExact(['key_secret' => 'topsecret']);
        $this->assertStringNotContainsString('topsecret', $this->asOwner(1)->getJson('/api/v1/payment-links/settings')->getContent());

        $id = $this->asOwner(1)->postJson('/api/v1/payment-links/invoices/1', ['amount' => 50000])->assertStatus(201)->json('id');
        $this->asOwner(1)->getJson("/api/v1/payment-links/$id")->assertOk();
        $this->asOwner(2)->getJson("/api/v1/payment-links/$id")->assertStatus(404);                  // other tenant
        $this->asOwner(2)->postJson('/api/v1/payment-links/invoices/1')->assertStatus(404);          // other tenant's invoice
        $this->asOwner(1)->postJson("/api/v1/payment-links/$id/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        $this->asOwner(3)->getJson('/api/v1/payment-links/settings')->assertStatus(402);             // not licensed

        DB::table('users')->insert(['id' => 9, 'name' => 'Clerk', 'email' => 'clerk@example.test', 'role' => 'user', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(\Crater\Models\User::find(9))->withHeaders(['company' => '1'])->getJson('/api/v1/payment-links/settings')->assertStatus(403);
    }

    // ---------------------------------------------------------------------------------- mobile push (invoice paid / payment failed)

    protected function pushSetup(): void
    {
        require_once base_path('database/migrations/2026_12_31_000100_create_device_tokens_and_push_tickets.php');
        (new \CreateDeviceTokensAndPushTickets())->up();
        Schema::create('user_company', function ($t) {
            $t->increments('id');
            $t->integer('user_id');
            $t->integer('company_id');
        });
        DB::table('companies')->where('id', 1)->update(['owner_id' => 1]);
        if (! DB::table('companies')->where('id', 1)->exists()) {
            DB::table('companies')->insert(['id' => 1, 'name' => 'Co 1', 'owner_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('user_company')->insert(['user_id' => 1, 'company_id' => 1]);
        DB::table('device_tokens')->insert(['user_id' => 1, 'platform' => 'android', 'token' => 'ExponentPushToken[OWNER00001]', 'created_at' => now(), 'updated_at' => now()]);
        config(['mobile.push.enabled' => true]);
        Http::fake(['exp.host/*' => Http::response(['data' => [['status' => 'ok', 'id' => 'tkt-9']]])]);
    }

    public function test_paid_and_failed_webhooks_push_to_the_invoice_owner_after_commit()
    {
        $this->pushSetup();
        $link = $this->link(1);
        $remote = DB::table('payment_links')->where('id', $link['id'])->value('gateway_link_id');

        $this->deliver(1, $this->paidEvent($remote, 'pay_push', 100000), 'evt_push_paid')->assertOk()->assertJsonPath('status', 'processed');
        Http::assertSent(function ($request) {
            $m = $request->data()[0];

            return $m['to'] === 'ExponentPushToken[OWNER00001]' && $m['title'] === 'Invoice paid'
                && strpos($m['body'], '1,000.00') !== false && $m['data']['type'] === 'invoice.paid' && $m['data']['invoice_id'] === 1;
        });

        // redelivery is a duplicate: no second push
        $this->deliver(1, $this->paidEvent($remote, 'pay_push', 100000), 'evt_push_paid')->assertJsonPath('status', 'duplicate');
        Http::assertSentCount(1);

        $failed = ['event' => 'payment.failed', 'payload' => [
            'payment_link' => ['entity' => ['id' => $remote]],
            'payment' => ['entity' => ['id' => 'pay_bad', 'amount' => 25000, 'status' => 'failed']],
        ]];
        $this->deliver(1, $failed, 'evt_push_failed')->assertOk()->assertJsonPath('status', 'processed');
        Http::assertSentCount(2);
        Http::assertSent(function ($request) {
            return $request->data()[0]['data']['type'] === 'payment.failed' && strpos($request->data()[0]['body'], '250.00') !== false;
        });

        // an unknown link is ignored, no push
        $unknown = ['event' => 'payment.failed', 'payload' => ['payment_link' => ['entity' => ['id' => 'plink_nope']], 'payment' => ['entity' => ['id' => 'x', 'amount' => 1]]]];
        $this->deliver(1, $unknown, 'evt_push_unknown')->assertJsonPath('status', 'ignored');
        Http::assertSentCount(2);
    }

    public function test_payment_webhooks_never_push_while_push_is_disabled()
    {
        $this->pushSetup();
        config(['mobile.push.enabled' => false]);
        $link = $this->link(1);
        $remote = DB::table('payment_links')->where('id', $link['id'])->value('gateway_link_id');

        $this->deliver(1, $this->paidEvent($remote, 'pay_quiet', 100000), 'evt_quiet')->assertOk()->assertJsonPath('status', 'processed');
        Http::assertNothingSent();
    }
}
