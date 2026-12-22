<?php

namespace Tests\Feature\ServiceApi;

use Crater\Http\Middleware\EnsureServiceApiEnabled;
use Crater\Models\Payment;
use Crater\Models\User;
use Crater\Services\ServiceApi\ExternalRefGuard;
use Crater\Services\ServiceApi\InvoiceService;
use Crater\Services\ServiceApi\ServiceUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Review findings (HIGH-1..3, MED-4..9, LOW) plus the extra scenarios: key overlap, revoked mid-flight, replay through the
 * durable ledger only, parallel identical requests, parallel numbering, hostile / oversized input, PII-free audit rows.
 */
class ServiceApiHardeningTest extends ServiceApiTestCase
{
    protected function tearDown(): void
    {
        EnsureServiceApiEnabled::$dbSafe = null;
        EnsureServiceApiEnabled::$retryAt = null;
        parent::tearDown();
    }

    /** @return array of decoded JSON outputs, one per helper process, all started at the same instant */
    protected function parallel(string $op, array $argsPerProcess): array
    {
        $startAt = microtime(true) + 6;
        $procs = [];
        foreach ($argsPerProcess as $args) {
            $cmd = [PHP_BINARY, '-d', 'error_reporting=24575', '-d', 'display_errors=0', base_path('tests/Support/parallel_ops.php'), $op, (string) static::$companyId, (string) $startAt, json_encode($args)];
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
            $procs[] = [$proc, $pipes];
        }
        $out = [];
        foreach ($procs as [$proc, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            $this->assertSame(0, proc_close($proc), 'helper failed: '.substr($stderr.$stdout, 0, 600));
            $out[] = json_decode($stdout, true);
        }

        return $out;
    }

    protected function usd(): int
    {
        return (int) (DB::table('currencies')->where('code', 'USD')->value('id') ?: DB::table('currencies')->insertGetId([
            'name' => 'US Dollar', 'code' => 'USD', 'symbol' => '$', 'precision' => 2, 'thousand_separator' => ',', 'decimal_separator' => '.',
            'swap_currency_symbol' => false, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    // ------------------------------------------------------------------ HIGH-1

    public function test_service_user_pivot_row_is_created_once_not_on_every_request()
    {
        $cid = DB::table('companies')->insertGetId(['name' => 'Service API Test Co', 'owner_id' => static::$ownerId, 'created_at' => now(), 'updated_at' => now()]);
        $token = $this->makeKey(['customers:write', 'documents:read'], null, $cid);
        for ($i = 0; $i < 4; $i++) {
            $this->api('GET', '/api/v1/service/ping', [], $token)->assertOk();
        }
        $user = User::where('email', 'service+company'.$cid.'@service.invalid')->firstOrFail();
        $this->assertSame(1, DB::table('user_company')->where('user_id', $user->id)->where('company_id', $cid)->count());

        DB::table('user_company')->where('company_id', $cid)->delete();
        DB::table('service_api_keys')->where('company_id', $cid)->delete();
        DB::table('users')->where('id', $user->id)->delete();
        DB::table('companies')->where('id', $cid)->delete();
    }

    public function test_service_user_first_call_race_on_the_unique_email_never_500s()
    {
        $cid = DB::table('companies')->insertGetId(['name' => 'Service API Test Co', 'owner_id' => static::$ownerId, 'created_at' => now(), 'updated_at' => now()]);
        $email = 'service+company'.$cid.'@service.invalid';
        // the "other request": inserts the same user right before our INSERT runs
        User::creating(function ($u) use ($email) {
            static $done = false;
            if (! $done && $u->email === $email) {
                $done = true;
                DB::table('users')->insert(['name' => 'racer', 'email' => $email, 'password' => 'x', 'role' => 'service', 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        // the savepoint-less failure must be absorbed: read-the-winner instead of an exception
        $user = ServiceUser::forCompany($cid);
        $this->assertSame($email, $user->email);
        $this->assertSame('racer', $user->name);
        $this->assertSame(1, DB::table('user_company')->where('user_id', $user->id)->where('company_id', $cid)->count());

        DB::table('user_company')->where('company_id', $cid)->delete();
        DB::table('users')->where('id', $user->id)->delete();
        DB::table('companies')->where('id', $cid)->delete();
    }

    // ------------------------------------------------------------------ HIGH-2

    public function test_two_processes_issuing_credit_notes_in_parallel_cannot_over_credit_or_over_refund()
    {
        [$inv] = $this->paidInvoice(100000); // total 118000, paid 118000
        $mk = function ($tag) use ($inv) {
            return $this->refundBody($inv['external_ref'], 70000, 70000, ['external_ref' => 'hub:refund:par-'.$tag.'-'.bin2hex(random_bytes(3))]);
        };
        $res = $this->parallel('credit_note', [$mk('a'), $mk('b')]);

        $created = array_values(array_filter($res, function ($r) {
            return ($r['state'] ?? null) === 'created';
        }));
        $rejected = array_values(array_filter($res, function ($r) {
            return ($r['error'] ?? null) === 'exceeds_invoice';
        }));
        $this->assertCount(1, $created, json_encode($res));
        $this->assertCount(1, $rejected, json_encode($res));

        $invoiceId = DB::table('invoices')->where('company_id', static::$companyId)->where('external_ref', $inv['external_ref'])->value('id');
        $credited = (int) DB::table('sales_notes')->where('invoice_id', $invoiceId)->where('note_type', 'CREDIT')->sum('total');
        $refunded = (int) DB::table('credit_settlements')->where('company_id', static::$companyId)->where('kind', 'REFUND')
            ->whereIn('source_id', DB::table('sales_notes')->where('invoice_id', $invoiceId)->pluck('id'))->sum('amount');
        $this->assertLessThanOrEqual(118000, $credited);
        $this->assertLessThanOrEqual(118000, $refunded);
        $this->assertSame(70000, $credited);
    }

    // ------------------------------------------------------------------ HIGH-3

    public function test_two_parallel_identical_invoice_requests_create_one_document()
    {
        $cust = $this->customer();
        $body = $this->invoiceBody($cust);
        $res = $this->parallel('invoice', [$body, $body]);

        foreach ($res as $r) { // the twin either replays or is told to retry shortly (409 request_in_progress): never a 5xx
            $this->assertTrue(! isset($r['error']) || $r['error'] === 'request_in_progress', json_encode($res));
        }
        $states = array_column($res, 'state');
        $this->assertContains('created', $states, json_encode($res));
        $this->assertSame(1, DB::table('invoices')->where('company_id', static::$companyId)->where('external_ref', $body['external_ref'])->count());
        $this->assertSame(1, DB::table('service_api_documents')->where('company_id', static::$companyId)->where('external_ref', $body['external_ref'])->where('state', 'done')->count());
    }

    public function test_crash_after_document_creation_before_ledger_write_completes_as_replay_not_500()
    {
        $cust = $this->customer();
        $body = $this->invoiceBody($cust);
        $first = $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(201);

        // simulated crash: the invoice exists, the ledger row is gone (stale takeover / process died before markDone)
        DB::table('service_api_documents')->where('company_id', static::$companyId)->where('external_ref', $body['external_ref'])->delete();

        $again = $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(200);
        $this->assertTrue($again->json('replayed'));
        $this->assertSame($first->json('id'), $again->json('id'));
        $this->assertSame(1, DB::table('invoices')->where('company_id', static::$companyId)->where('external_ref', $body['external_ref'])->count());
        $this->assertSame('done', DB::table('service_api_documents')->where('company_id', static::$companyId)->where('external_ref', $body['external_ref'])->value('state'));
    }

    public function test_stale_pending_claim_with_an_existing_document_completes_as_replay()
    {
        $cust = $this->customer();
        $body = $this->invoiceBody($cust);
        $first = $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(201);
        DB::table('service_api_documents')->where('company_id', static::$companyId)->where('external_ref', $body['external_ref'])
            ->update(['state' => 'pending', 'updated_at' => now()->subHour()]);

        $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(200)->assertJson(['replayed' => true, 'id' => $first->json('id')]);
    }

    public function test_guard_turns_a_unique_violation_from_create_into_a_replay()
    {
        $cust = $this->customer();
        $body = $this->invoiceBody($cust);
        $first = $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(201);
        DB::table('service_api_documents')->where('company_id', static::$companyId)->where('external_ref', $body['external_ref'])->delete();

        // the "twin" request: claim succeeds (row was deleted), creation then hits invoices_company_external_ref_unique
        $user = ServiceUser::forCompany(static::$companyId);
        [$state, $id] = app(ExternalRefGuard::class)->run(static::$companyId, $body['external_ref'], 'invoice', ExternalRefGuard::hash('invoice', $body), null, function () use ($user, $body) {
            return app(InvoiceService::class)->create(static::$companyId, $user->id, $body['external_ref'], $body)->id;
        });
        $this->assertSame('replayed', $state);
        $this->assertSame($first->json('id'), $id);
    }

    // ------------------------------------------------------------------ MED-4 / MED-5

    public function test_failure_limiter_never_blocks_a_valid_key_and_failures_do_not_flood_the_audit_table()
    {
        config(['service_api.auth_fail_limit' => 3, 'service_api.auth_fail_ip_limit' => 6]);
        $prefix = $this->keyModel($this->keys['all'])->key_prefix;
        $before = (int) DB::table('service_api_audit')->max('id');

        $codes = [];
        for ($i = 0; $i < 5; $i++) { // existing prefix, wrong secret
            $codes[] = $this->api('GET', '/api/v1/service/ping', [], 'tbk_live_'.$prefix.'_'.str_repeat('x', 43))->getStatusCode();
        }
        $this->assertSame([401, 401, 401, 429, 429], $codes);

        for ($i = 0; $i < 20; $i++) { // attacker-chosen unknown prefixes
            $this->api('GET', '/api/v1/service/ping', [], 'tbk_live_'.substr(md5((string) $i), 0, 8).'_'.str_repeat('y', 43));
        }

        // the real caller, same IP, is still served
        $this->api('GET', '/api/v1/service/ping')->assertOk();

        $rows = DB::table('service_api_audit')->where('id', '>', $before)->count();
        $this->assertLessThanOrEqual(2, $rows, 'only the valid call (+ at most one sampled failure row) may be audited, got '.$rows);
        $this->assertSame(0, DB::table('service_api_audit')->where('id', '>', $before)->where('error_code', 'too_many_attempts')->count());
    }

    // ------------------------------------------------------------------ MED-6

    public function test_overflowing_amounts_are_422_never_500_and_a_zero_total_is_refused()
    {
        $cust = $this->customer();
        $big = $this->invoiceBody($cust, [], 3000000000);
        $big['items'][0]['quantity'] = 1000000;
        $r = $this->api('POST', '/api/v1/service/invoices', $big);
        $this->assertSame(422, $r->getStatusCode(), $r->getContent());
        $this->assertSame('amount_out_of_range', $r->json('error'));

        $huge = $this->invoiceBody($cust, [], 1000000000000);
        $this->assertSame(422, $this->api('POST', '/api/v1/service/invoices', $huge)->getStatusCode());

        $zero = $this->invoiceBody($cust, [], 0);
        $z = $this->api('POST', '/api/v1/service/invoices', $zero);
        $this->assertSame(422, $z->getStatusCode(), $z->getContent());
        $this->assertSame('zero_total_invoice', $z->json('error'));
    }

    // ------------------------------------------------------------------ MED-7

    public function test_foreign_currency_invoice_and_payment_round_base_amounts_half_up()
    {
        $usd = $this->usd();
        $cust = $this->customer('BILL_OF_SUPPLY', ['currency' => 'USD', 'state_code' => null, 'gst_treatment' => 'OVERSEAS']);
        $body = $this->invoiceBody($cust, ['currency' => 'USD', 'exchange_rate' => 83.25, 'taxes' => [], 'tax_total' => 0], 1234, 0, '96');
        $body['total'] = 1234;
        $body['paid'] = $this->paid(1234);
        $r = $this->api('POST', '/api/v1/service/invoices', $body);
        $this->assertSame(201, $r->getStatusCode(), $r->getContent());

        $inv = DB::table('invoices')->find($r->json('id'));
        $this->assertSame(102731, (int) $inv->base_total); // 1234 x 83.25 = 102730.5 -> half up
        $this->assertSame(0, (int) $inv->base_due_amount);
        $this->assertSame(102731, (int) DB::table('payments')->where('invoice_id', $inv->id)->value('base_amount'));
        $this->assertSame($usd, (int) $inv->currency_id);
    }

    // ------------------------------------------------------------------ MED-8

    public function test_credit_note_by_items_cannot_carry_more_tax_than_the_invoice_had()
    {
        $cust = $this->customer();
        $body = $this->invoiceBody($cust, [], 100000, 500, '27'); // inter-state 5 %: tax 5000, total 105000
        $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(201);

        $note = [
            'external_ref' => $this->ref('hub:refund:'), 'invoice_ref' => $body['external_ref'], 'reason_code' => 'GOODWILL',
            'items' => [['name' => 'Goodwill', 'quantity' => 1, 'unit_price' => 80000, 'tax_rate_bp' => 1800, 'sac_hsn' => '998314']], // tax 14400 > 5000, total 94400 < 105000
        ];
        $r = $this->api('POST', '/api/v1/service/credit-notes', $note);
        $this->assertSame(422, $r->getStatusCode(), $r->getContent());
        $this->assertSame('exceeds_invoice', $r->json('error'));
    }

    public function test_bill_of_supply_credit_note_by_items_carries_no_tax_decided_by_the_customer_document_type()
    {
        $cust = $this->customer('BILL_OF_SUPPLY');
        $body = $this->invoiceBody($cust, [], 100000, 0);
        $body['taxes'] = [];
        $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(201);
        // a number series that does NOT start with BOS-: the decision must come from customers.document_type
        DB::table('invoices')->where('company_id', static::$companyId)->where('external_ref', $body['external_ref'])->update(['invoice_number' => 'XYZ-000001']);

        $note = [
            'external_ref' => $this->ref('hub:refund:'), 'invoice_ref' => $body['external_ref'], 'reason_code' => 'GOODWILL',
            'items' => [['name' => 'Goodwill', 'quantity' => 1, 'unit_price' => 10000, 'tax_rate_bp' => 1800, 'sac_hsn' => '998314']],
        ];
        $r = $this->api('POST', '/api/v1/service/credit-notes', $note);
        $this->assertSame(201, $r->getStatusCode(), $r->getContent());
        $this->assertSame(10000, (int) DB::table('sales_notes')->find($r->json('id'))->total);
    }

    // ------------------------------------------------------------------ LOW

    public function test_pdf_route_is_not_double_throttled_and_service_group_has_no_api_throttle()
    {
        $service = collect(Route::getRoutes()->getRoutes())->filter(function ($r) {
            return strpos($r->uri(), 'api/v1/service') === 0;
        });
        $this->assertGreaterThan(5, $service->count());
        foreach ($service as $route) {
            $mw = app('router')->gatherRouteMiddleware($route);
            $throttles = array_values(array_filter($mw, function ($m) {
                return is_string($m) && stripos($m, 'ThrottleRequests') !== false;
            }));
            if (strpos($route->uri(), '/pdf/') !== false) {
                $this->assertCount(1, $throttles, $route->uri());
                $this->assertStringEndsWith(':30,1', $throttles[0]);
            } else {
                $this->assertSame([], $throttles, $route->uri().' still carries '.json_encode($throttles));
            }
        }
    }

    public function test_service_payment_suppression_is_scoped_to_the_payment_pdf_job_only()
    {
        $before = config('queue.default');
        \Illuminate\Support\Facades\Queue::fake();
        [$body] = $this->paidInvoice();

        $this->assertSame($before, config('queue.default'), 'queue.default must not be swapped');
        $this->assertFalse(Payment::$skipPdfJob);
        \Illuminate\Support\Facades\Queue::assertNotPushed(\Crater\Jobs\GeneratePaymentPdfJob::class);

        // outside the service window the normal hook is intact
        \Illuminate\Support\Facades\Queue::fake();
        Payment::create(['payment_number' => 'PAY-T'.random_int(1, 999999), 'payment_date' => now()->toDateString(), 'amount' => 1, 'company_id' => static::$companyId,
            'invoice_id' => DB::table('invoices')->where('company_id', static::$companyId)->value('id'), 'customer_id' => DB::table('customers')->where('company_id', static::$companyId)->value('id'),
            'payment_method_id' => DB::table('payment_methods')->where('company_id', static::$companyId)->value('id'), 'currency_id' => static::$inr, 'exchange_rate' => 1, 'base_amount' => 1]);
        \Illuminate\Support\Facades\Queue::assertPushed(\Crater\Jobs\GeneratePaymentPdfJob::class);
        $this->assertNotEmpty($body);
    }

    public function test_service_endpoints_refuse_with_503_when_the_prepare_self_test_fails()
    {
        EnsureServiceApiEnabled::$dbSafe = false;
        EnsureServiceApiEnabled::$retryAt = time() + 100;
        $r = $this->api('GET', '/api/v1/service/ping');
        $this->assertSame(503, $r->getStatusCode());
        $this->assertSame('db_unsafe_prepares', $r->json('error'));

        EnsureServiceApiEnabled::$dbSafe = null; // healthy connection => the self-test passes and caches
        $this->api('GET', '/api/v1/service/ping')->assertOk();
        $this->assertTrue(EnsureServiceApiEnabled::$dbSafe);
    }

    // ------------------------------------------------------------------ extra scenarios

    public function test_key_rotation_overlap_two_active_keys_then_revoke_old_mid_flight()
    {
        $old = $this->makeKey(['documents:read']);
        $new = app(\Crater\Services\ServiceApi\KeyManager::class)->rotate($this->keyModel($old))['token'];

        $this->api('GET', '/api/v1/service/ping', [], $old)->assertOk();
        $this->api('GET', '/api/v1/service/ping', [], $new)->assertOk(); // overlap: both valid

        $this->keyModel($old)->forceFill(['revoked_at' => now()])->save(); // revoked between two calls of the same client
        $this->api('GET', '/api/v1/service/ping', [], $old)->assertStatus(401)->assertJson(['error' => 'key_revoked']);
        $this->api('GET', '/api/v1/service/ping', [], $new)->assertOk();
    }

    public function test_replay_after_the_24h_idempotency_window_uses_the_external_ref_ledger_only()
    {
        $cust = $this->customer();
        $body = $this->invoiceBody($cust);
        $first = $this->api('POST', '/api/v1/service/invoices', $body, 'all', ['Idempotency-Key' => 'win-first-1'])->assertStatus(201);

        DB::table('idempotency_keys')->delete(); // the 24 h window is over (rows pruned)
        $again = $this->api('POST', '/api/v1/service/invoices', $body, 'all', ['Idempotency-Key' => 'win-second-2'])->assertStatus(200);
        $this->assertTrue($again->json('replayed'));
        $this->assertSame($first->json('id'), $again->json('id'));
        $this->assertSame(1, DB::table('invoices')->where('company_id', static::$companyId)->where('external_ref', $body['external_ref'])->count());
    }

    public function test_parallel_invoices_for_different_customers_get_distinct_gapless_numbers()
    {
        $bodies = [];
        foreach (['a', 'b', 'c'] as $t) {
            $bodies[] = $this->invoiceBody($this->customer());
        }
        $res = $this->parallel('invoice', $bodies);
        $ids = array_column($res, 'id');
        $this->assertCount(3, array_filter($ids), json_encode($res));

        $numbers = DB::table('invoices')->whereIn('id', $ids)->pluck('invoice_number')->all();
        $this->assertCount(3, array_unique($numbers));
        $seq = array_map(function ($n) {
            return (int) substr($n, 4, 6);
        }, $numbers);
        sort($seq);
        $this->assertSame(range($seq[0], $seq[0] + 2), $seq, implode(',', $numbers));
    }

    public function test_hostile_and_oversized_payloads_are_rejected_cleanly()
    {
        $cust = $this->customer();
        $evil = $this->invoiceBody($cust, ['external_ref' => "x'; DROP TABLE invoices;--"]);
        $this->assertSame(422, $this->api('POST', '/api/v1/service/invoices', $evil)->getStatusCode());

        $r = $this->api('GET', '/api/v1/service/documents?external_ref_prefix='.urlencode("' OR 1=1 --"));
        $this->assertContains($r->getStatusCode(), [200, 422]);
        if ($r->getStatusCode() === 200) {
            $this->assertSame([], $r->json('data') ?? $r->json('documents') ?? []);
        }
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('invoices'));

        // > 64 KB body (the Vercel edge would reject it with 403 before it gets here; the app must still never 500)
        $big = $this->invoiceBody($cust, ['notes' => str_repeat('A', 70000)]);
        $r = $this->api('POST', '/api/v1/service/invoices', $big);
        $this->assertSame(422, $r->getStatusCode(), substr($r->getContent(), 0, 300));

        // a quote in a name is data, stored literally
        $this->customer('INVOICE', ['name' => "O'Brien \"Ltd\"; --"]);
    }

    public function test_audit_rows_never_contain_pii_or_bodies()
    {
        $this->customer('INVOICE', ['name' => 'Zed Unique Person', 'email' => 'zed.unique@example.test', 'phone' => '+919812345678']);
        $cust = $this->customer();
        $this->api('POST', '/api/v1/service/invoices', $this->invoiceBody($cust, ['notes' => 'secret-note-xyz']));

        $dump = json_encode(DB::table('service_api_audit')->where('company_id', static::$companyId)->get());
        foreach (['Zed Unique', 'zed.unique@example.test', '9812345678', 'secret-note-xyz', 'buyer@example.test', 'Acme Buyer'] as $needle) {
            $this->assertStringNotContainsString($needle, $dump);
        }
    }
}
