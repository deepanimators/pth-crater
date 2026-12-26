<?php

namespace Tests\Feature\PublicApi;

use Illuminate\Support\Facades\DB;
use Tests\Support\PublicApiTestCase;

/**
 * Public API writes for invoices, estimates and payments: scopes, idempotency, tenant scoping, numbering and payment
 * application going through the same model code as the admin app. sqlite only (see PublicApiTestCase).
 */
class PublicApiDocumentWritesTest extends PublicApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // the defaults every real company gets in Company::setupDefaultData()
        foreach ([$this->companyA, $this->companyB] as $company) {
            \Crater\Models\CompanySetting::setSettings([
                'currency' => '1', 'tax_per_item' => 'NO', 'discount_per_item' => 'NO',
                'invoice_number_format' => '{{SERIES:INV}}{{DELIMITER:-}}{{SEQUENCE:6}}{{DELIMITER:/}}{{DATE_FORMAT:m}}{{DELIMITER:/}}{{DATE_FORMAT:Y}}',
                'bill_of_supply_number_format' => '{{SERIES:BOS}}{{DELIMITER:-}}{{SEQUENCE:6}}{{DELIMITER:/}}{{DATE_FORMAT:m}}{{DELIMITER:/}}{{DATE_FORMAT:Y}}',
                'estimate_number_format' => '{{SERIES:EST}}{{DELIMITER:-}}{{SEQUENCE:6}}',
                'payment_number_format' => '{{SERIES:PAY}}{{DELIMITER:-}}{{SEQUENCE:6}}',
            ], $company->id);
        }
    }

    private function invoiceBody(int $customerId, array $extra = []): array
    {
        return $extra + [
            'invoice_date' => '2026-12-10', 'due_date' => '2026-12-20', 'customer_id' => $customerId,
            'sub_total' => 20000, 'total' => 20000, 'tax' => 0, 'discount' => 0, 'discount_val' => 0, 'template_name' => 'invoice1',
            'items' => [['name' => 'Consulting', 'quantity' => 2, 'price' => 10000, 'total' => 20000, 'discount' => 0, 'discount_val' => 0, 'tax' => 0]],
        ];
    }

    private function writeKey($company = null, array $extra = []): array
    {
        [$token] = $this->makeKey($company ?: $this->companyA, array_merge(['invoices:write', 'estimates:write', 'payments:write', 'invoices:read', 'payments:read'], $extra));

        return $this->bearer($token);
    }

    private function idem(string $k): array
    {
        return ['Idempotency-Key' => $k.'-0123456789'];
    }

    public function test_scopes_are_listed_and_writes_need_their_own_scope(): void
    {
        $this->assertContains('invoices:write', \Modules\PublicApi\Support\Scopes::all());
        $this->assertContains('estimates:write', \Modules\PublicApi\Support\Scopes::all());
        $this->assertContains('payments:write', \Modules\PublicApi\Support\Scopes::all());

        $customer = $this->customerFor($this->companyA, 'Scope Co');
        [$ro] = $this->makeKey($this->companyA, ['invoices:read', 'estimates:read', 'payments:read', 'customers:write']);
        $h = $this->bearer($ro) + $this->idem('scope');

        $this->postJson('/api/public/v1/invoices', $this->invoiceBody($customer->id), $h)->assertStatus(403)->assertJsonPath('error.code', 'insufficient_scope');
        $this->postJson('/api/public/v1/estimates', [], $h)->assertStatus(403);
        $this->postJson('/api/public/v1/payments', [], $h)->assertStatus(403);
        $this->putJson('/api/public/v1/invoices/1', [], $h)->assertStatus(403);
        $this->putJson('/api/public/v1/estimates/1', [], $h)->assertStatus(403);
        $this->putJson('/api/public/v1/payments/1', [], $h)->assertStatus(403);
        $this->assertSame(0, DB::table('invoices')->count());

        // write does not imply the other resources' writes
        $this->postJson('/api/public/v1/invoices', $this->invoiceBody($customer->id), $this->bearer($this->makeKey($this->companyA, ['payments:write'])[0]) + $this->idem('x'))->assertStatus(403);
    }

    public function test_create_invoice_is_numbered_by_the_app_and_owned_by_the_key_company(): void
    {
        $customer = $this->customerFor($this->companyA, 'Numbered Co');
        $h = $this->writeKey();

        $r = $this->postJson('/api/public/v1/invoices', $this->invoiceBody($customer->id, ['invoiceSend' => true, 'status' => 'PAID', 'company_id' => $this->companyB->id]), $h + $this->idem('inv1'))
            ->assertStatus(201);

        $row = DB::table('invoices')->find($r->json('data.id'));
        $this->assertSame($this->companyA->id, (int) $row->company_id, 'tenant comes from the key, never the body');
        $this->assertSame($this->ownerA->id, (int) $row->creator_id);
        $this->assertSame('DRAFT', $row->status, 'client cannot send or set the status');
        $this->assertSame('UNPAID', $row->paid_status);
        $this->assertMatchesRegularExpression('/^INV-0*1\//', $row->invoice_number, 'number from the app formatter: '.$row->invoice_number);
        $this->assertSame(1, (int) $row->sequence_number);
        $this->assertSame(20000, (int) $row->due_amount);
        $this->assertSame(1, DB::table('invoice_items')->where('invoice_id', $row->id)->count());
        $this->assertSame(1, $r->json('data.items') ? count($r->json('data.items')) : 0);

        $second = $this->postJson('/api/public/v1/invoices', $this->invoiceBody($customer->id), $h + $this->idem('inv2'))->assertStatus(201);
        $this->assertSame(2, (int) DB::table('invoices')->where('id', $second->json('data.id'))->value('sequence_number'), 'shared sequence advances');
        $this->assertNotSame($r->json('data.invoice_number'), $second->json('data.invoice_number'));

        // an explicit duplicate number is refused by the same unique rule as the app
        $this->postJson('/api/public/v1/invoices', $this->invoiceBody($customer->id, ['invoice_number' => $r->json('data.invoice_number')]), $h + $this->idem('inv3'))
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    }

    public function test_bill_of_supply_customer_gets_a_bos_number_without_tax(): void
    {
        $customer = $this->customerFor($this->companyA, 'Bos Co');
        DB::table('customers')->where('id', $customer->id)->update(['document_type' => 'BILL_OF_SUPPLY']);
        $r = $this->postJson('/api/public/v1/invoices', $this->invoiceBody($customer->id), $this->writeKey() + $this->idem('bos'))->assertStatus(201);

        $this->assertStringStartsWith('BOS-', $r->json('data.invoice_number'));
        $this->assertSame(0, $r->json('data.tax'));
    }

    public function test_post_requires_an_idempotency_key_and_replays_the_same_document(): void
    {
        $customer = $this->customerFor($this->companyA, 'Idem Co');
        $h = $this->writeKey();
        $body = $this->invoiceBody($customer->id);

        $this->postJson('/api/public/v1/invoices', $body, $h)->assertStatus(422)->assertJsonPath('error.code', 'idempotency_key_required');
        $this->postJson('/api/public/v1/estimates', [], $h)->assertStatus(422)->assertJsonPath('error.code', 'idempotency_key_required');
        $this->postJson('/api/public/v1/payments', [], $h)->assertStatus(422)->assertJsonPath('error.code', 'idempotency_key_required');
        $this->assertSame(0, DB::table('invoices')->count());

        $first = $this->postJson('/api/public/v1/invoices', $body, $h + $this->idem('once'))->assertStatus(201);
        $again = $this->postJson('/api/public/v1/invoices', $body, $h + $this->idem('once'))->assertStatus(201)->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json('data.id'), $again->json('data.id'));
        $this->assertSame(1, DB::table('invoices')->count());

        $this->postJson('/api/public/v1/invoices', ['total' => 1] + $body, $h + $this->idem('once'))->assertStatus(422)->assertJsonPath('error.code', 'idempotency_key_reused');
    }

    public function test_update_invoice_keeps_its_number_and_cannot_cross_tenants(): void
    {
        $customer = $this->customerFor($this->companyA, 'Edit Co');
        $h = $this->writeKey();
        $created = $this->postJson('/api/public/v1/invoices', $this->invoiceBody($customer->id), $h + $this->idem('e1'))->assertStatus(201);
        $id = $created->json('data.id');
        $number = $created->json('data.invoice_number');

        $edit = $this->invoiceBody($customer->id, ['sub_total' => 30000, 'total' => 30000]);
        $edit['items'][0] = ['name' => 'Consulting', 'quantity' => 3, 'price' => 10000, 'total' => 30000, 'discount' => 0, 'discount_val' => 0, 'tax' => 0];
        $this->putJson('/api/public/v1/invoices/'.$id, $edit, $h)->assertOk()->assertJsonPath('data.total', 30000)->assertJsonPath('data.invoice_number', $number);
        $this->assertSame(30000, (int) DB::table('invoices')->where('id', $id)->value('due_amount'));

        // other tenant: B's key sees A's invoice as 404 on PUT, and A's customer is invalid in B's body
        $hb = $this->writeKey($this->companyB);
        $this->putJson('/api/public/v1/invoices/'.$id, $edit, $hb)->assertStatus(404);
        $this->postJson('/api/public/v1/invoices', $this->invoiceBody($customer->id), $hb + $this->idem('xt'))->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->assertSame(1, DB::table('invoices')->count());
        $this->assertSame(30000, (int) DB::table('invoices')->where('id', $id)->value('total'), 'untouched by the cross-tenant attempt');
    }

    public function test_payment_is_applied_to_the_invoice_through_the_app_code(): void
    {
        $customer = $this->customerFor($this->companyA, 'Pay Co');
        $h = $this->writeKey();
        $inv = $this->postJson('/api/public/v1/invoices', $this->invoiceBody($customer->id), $h + $this->idem('p-inv'))->assertStatus(201)->json('data');

        $pay = $this->postJson('/api/public/v1/payments', [
            'payment_date' => '2026-12-11', 'customer_id' => $customer->id, 'invoice_id' => $inv['id'], 'amount' => 5000,
        ], $h + $this->idem('p1'))->assertStatus(201);

        $this->assertSame(5000, $pay->json('data.amount'));
        $this->assertNotEmpty($pay->json('data.payment_number'));
        $this->assertSame($this->companyA->id, (int) DB::table('payments')->where('id', $pay->json('data.id'))->value('company_id'));
        $this->assertSame(15000, (int) DB::table('invoices')->where('id', $inv['id'])->value('due_amount'), 'invoice due amount reduced');

        // update: pay the rest
        $this->putJson('/api/public/v1/payments/'.$pay->json('data.id'), [
            'payment_date' => '2026-12-11', 'customer_id' => $customer->id, 'invoice_id' => $inv['id'], 'amount' => 20000,
        ], $h)->assertOk()->assertJsonPath('data.amount', 20000)->assertJsonPath('data.payment_number', $pay->json('data.payment_number'));
        $this->assertSame(0, (int) DB::table('invoices')->where('id', $inv['id'])->value('due_amount'));
    }

    public function test_payment_cannot_reference_another_tenants_invoice_or_customer(): void
    {
        $custA = $this->customerFor($this->companyA, 'A Co');
        $custB = $this->customerFor($this->companyB, 'B Co');
        $invB = $this->invoiceFor($this->companyB, $custB, 'INV-B-1');
        $h = $this->writeKey();

        $this->postJson('/api/public/v1/payments', ['payment_date' => '2026-12-11', 'customer_id' => $custA->id, 'invoice_id' => $invB, 'amount' => 100], $h + $this->idem('x1'))
            ->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['invoice_id']]]);
        $this->postJson('/api/public/v1/payments', ['payment_date' => '2026-12-11', 'customer_id' => $custB->id, 'amount' => 100], $h + $this->idem('x2'))
            ->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['customer_id']]]);
        $this->assertSame(11800, (int) DB::table('invoices')->where('id', $invB)->value('due_amount'));
        $this->assertSame(0, DB::table('payments')->count());

        // and a key of B cannot edit A's payment
        $ok = $this->postJson('/api/public/v1/payments', ['payment_date' => '2026-12-11', 'customer_id' => $custA->id, 'amount' => 100], $h + $this->idem('x3'))->assertStatus(201);
        $this->putJson('/api/public/v1/payments/'.$ok->json('data.id'), ['payment_date' => '2026-12-11', 'customer_id' => $custB->id, 'amount' => 1], $this->writeKey($this->companyB))->assertStatus(404);
    }

    public function test_estimates_create_and_update_with_app_numbering(): void
    {
        $customer = $this->customerFor($this->companyA, 'Quote Co');
        $h = $this->writeKey();
        $body = [
            'estimate_date' => '2026-12-10', 'expiry_date' => '2026-12-31', 'customer_id' => $customer->id,
            'sub_total' => 5000, 'total' => 5000, 'tax' => 0, 'discount' => 0, 'discount_val' => 0, 'template_name' => 'estimate1',
            'items' => [['name' => 'Design', 'quantity' => 1, 'price' => 5000, 'total' => 5000, 'discount' => 0, 'discount_val' => 0, 'tax' => 0]],
        ];

        $r = $this->postJson('/api/public/v1/estimates', $body + ['estimateSend' => true], $h + $this->idem('est1'))->assertStatus(201);
        $this->assertSame($this->companyA->id, (int) DB::table('estimates')->where('id', $r->json('data.id'))->value('company_id'));
        $this->assertNotEmpty($r->json('data.estimate_number'));
        $this->assertSame('DRAFT', DB::table('estimates')->where('id', $r->json('data.id'))->value('status'));

        $body['total'] = 6000;
        $body['sub_total'] = 6000;
        $body['items'][0]['price'] = 6000;
        $body['items'][0]['total'] = 6000;
        $this->putJson('/api/public/v1/estimates/'.$r->json('data.id'), $body, $h)->assertOk()
            ->assertJsonPath('data.total', 6000)->assertJsonPath('data.estimate_number', $r->json('data.estimate_number'));

        $this->putJson('/api/public/v1/estimates/'.$r->json('data.id'), $body, $this->writeKey($this->companyB))->assertStatus(404);
    }

    public function test_validation_failures_use_the_public_envelope_and_write_nothing(): void
    {
        $h = $this->writeKey();
        $this->postJson('/api/public/v1/invoices', [], $h + $this->idem('v1'))->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->postJson('/api/public/v1/estimates', [], $h + $this->idem('v2'))->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->postJson('/api/public/v1/payments', [], $h + $this->idem('v3'))->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->assertSame(0, DB::table('invoices')->count() + DB::table('estimates')->count() + DB::table('payments')->count());
    }

    public function test_public_api_writes_use_the_server_side_totals_recompute(): void
    {
        $lines = [];
        \Crater\Services\Documents\DocumentTotalsRecomputer::$logger = function ($l) use (&$lines) {
            $lines[] = $l;
        };
        $customer = $this->customerFor($this->companyA, 'Recompute Co');
        $h = $this->writeKey();
        $body = $this->invoiceBody($customer->id, ['total' => 99999]); // sub_total 20000, no tax: the right total is 20000

        // default (warn): stored as sent, logged with the public_api source
        $r = $this->postJson('/api/public/v1/invoices', $body, $h + $this->idem('rc1'))->assertStatus(201);
        $this->assertSame(99999, (int) DB::table('invoices')->where('id', $r->json('data.id'))->value('total'));
        $this->assertCount(1, $lines);
        $this->assertSame('public_api', json_decode(substr($lines[0], 17), true)['source']);

        // enforce: the server total wins, on create and on update
        \Crater\Models\CompanySetting::setSettings(['totals_recompute' => 'enforce'], $this->companyA->id);
        $r2 = $this->postJson('/api/public/v1/invoices', $body, $h + $this->idem('rc2'))->assertStatus(201);
        $this->assertSame(20000, (int) DB::table('invoices')->where('id', $r2->json('data.id'))->value('total'));
        $this->assertSame(20000, (int) DB::table('invoices')->where('id', $r2->json('data.id'))->value('due_amount'));
        $this->putJson('/api/public/v1/invoices/'.$r2->json('data.id'), $body, $h)->assertOk();
        $this->assertSame(20000, (int) DB::table('invoices')->where('id', $r2->json('data.id'))->value('total'));

        \Crater\Services\Documents\DocumentTotalsRecomputer::$logger = null;
    }
}
