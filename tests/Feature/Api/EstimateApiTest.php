<?php

namespace Tests\Feature\Api;

use Crater\Mail\EstimateViewedMail;
use Crater\Models\Estimate;
use Crater\Models\Invoice;
use Crater\Models\User;

class EstimateApiTest extends ApiTestCase
{
    use ApiFixtures;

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

    private function h()
    {
        return $this->actAs($this->a, $this->ca);
    }

    public function test_guests_get_401(): void
    {
        $this->getJson('api/v1/estimates')->assertStatus(401);
        $this->postJson('api/v1/estimates', [])->assertStatus(401);
        $this->getJson('api/v1/estimates/1')->assertStatus(401);
        $this->putJson('api/v1/estimates/1', [])->assertStatus(401);
        $this->postJson('api/v1/estimates/delete', [])->assertStatus(401);
        $this->postJson('api/v1/estimates/1/convert-to-invoice')->assertStatus(401);
        $this->postJson('api/v1/estimates/1/status', [])->assertStatus(401);
        $this->postJson('api/v1/estimates/1/send', [])->assertStatus(401);
        $this->getJson('api/v1/estimates/templates')->assertStatus(401);
    }

    public function test_create_show_update_list_filters(): void
    {
        $h = $this->h();
        $c = $this->makeCustomer($h, $this->ca, 'Acme');
        $num = $this->nextNumber($h, 'estimate', $c);
        $this->assertStringStartsWith('EST-', $num);

        $id = $h->postJson('api/v1/estimates', $this->estimatePayload($this->ca, $c, $num))->assertSuccessful()
            ->assertJsonPath('data.estimate_number', $num)->assertJsonPath('data.status', 'DRAFT')->json('data.id');
        $h->getJson("api/v1/estimates/$id")->assertOk()->assertJsonPath('data.customer_id', $c);

        $p = $this->estimatePayload($this->ca, $c, $num, 30000);
        $h->putJson("api/v1/estimates/$id", $p)->assertOk()->assertJsonPath('data.total', 30000)->assertJsonPath('data.estimate_number', $num);

        $h->getJson('api/v1/estimates?limit=5&page=1')->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertCount(1, $h->getJson("api/v1/estimates?customer_id=$c&status=DRAFT")->json('data'));
        $this->assertCount(0, $h->getJson('api/v1/estimates?status=ACCEPTED')->json('data'));
        $h->getJson('api/v1/estimates/templates')->assertOk();
    }

    public function test_validation_and_duplicate_number(): void
    {
        $h = $this->h();
        $h->postJson('api/v1/estimates', [])->assertStatus(422)->assertJsonValidationErrors(['estimate_date', 'customer_id', 'estimate_number', 'items', 'template_name']);
        $c = $this->makeCustomer($h, $this->ca, 'Acme');
        $h->postJson('api/v1/estimates', $this->estimatePayload($this->ca, $c, 'EST-000050/12/2026'))->assertSuccessful();
        $h->postJson('api/v1/estimates', $this->estimatePayload($this->ca, $c, 'EST-000050/12/2026'))->assertStatus(422)->assertJsonValidationErrors(['estimate_number']);
    }

    public function test_bill_of_supply_customer_estimate_has_no_tax(): void
    {
        $h = $this->h();
        $bos = $this->makeCustomer($h, $this->ca, 'BoS', 'BILL_OF_SUPPLY');
        $tt = $this->makeTaxType($h);
        $h->postJson('api/v1/estimates', $this->estimatePayload($this->ca, $bos, 'EST-000001/12/2026', 10000, $tt))->assertSuccessful()
            ->assertJsonPath('data.tax', 0)->assertJsonPath('data.total', 10000);
    }

    public function test_status_convert_to_invoice_and_delete(): void
    {
        $h = $this->h();
        $c = $this->makeCustomer($h, $this->ca, 'Acme');
        $id = $h->postJson('api/v1/estimates', $this->estimatePayload($this->ca, $c, 'EST-000001/12/2026'))->assertSuccessful()->json('data.id');

        $h->postJson("api/v1/estimates/$id/status", ['status' => 'SENT'])->assertOk();
        $this->assertSame('SENT', Estimate::find($id)->status);

        $inv = $h->postJson("api/v1/estimates/$id/convert-to-invoice")->assertSuccessful()->json('data.id');
        $this->assertSame($this->ca->id, Invoice::find($inv)->company_id);

        $h->postJson('api/v1/estimates/delete', ['ids' => [$id]])->assertOk();
        $this->assertNull(Estimate::find($id));
    }

    public function test_send_estimate_validation(): void
    {
        $h = $this->h();
        $c = $this->makeCustomer($h, $this->ca, 'Acme');
        $id = $h->postJson('api/v1/estimates', $this->estimatePayload($this->ca, $c, 'EST-000001/12/2026'))->assertSuccessful()->json('data.id');
        $h->postJson("api/v1/estimates/$id/send", [])->assertStatus(422);
        \Illuminate\Support\Facades\Mail::fake();
        $h->postJson("api/v1/estimates/$id/send", ['subject' => 's', 'body' => 'b', 'from' => 'a@example.com', 'to' => 'c@example.com'])->assertSuccessful();
        \Illuminate\Support\Facades\Mail::assertSent(\Crater\Mail\SendEstimateMail::class);
    }

    public function test_cross_tenant_list_does_not_leak(): void
    {
        $hb = $this->actAs($this->b, $this->cb);
        $cb = $this->makeCustomer($hb, $this->cb, 'B cust');
        $hb->postJson('api/v1/estimates', $this->estimatePayload($this->cb, $cb, 'EST-B-SECRET-1'))->assertSuccessful();
        $this->assertStringNotContainsString('EST-B-SECRET-1', $this->h()->getJson('api/v1/estimates?limit=100')->getContent());
        $this->assertStringNotContainsString('EST-B-SECRET-1', $this->h()->getJson('api/v1/estimates?search=SECRET&estimate_number=SECRET')->getContent());
    }

    public static function crossOps(): array
    {
        return [['show'], ['update'], ['delete'], ['status'], ['convert'], ['send'], ['send-preview'], ['bulk-delete']];
    }

    private const KNOWN = [
        'convert' => 'BUG: ConvertEstimateController (app/Http/Controllers/V1/Admin/Estimate/ConvertEstimateController.php) authorizes create(Invoice) only -> POST estimates/{id}/convert-to-invoice converts another tenant\'s estimate (200).',
        'bulk-delete' => 'BUG: POST estimates/delete (Estimate::deleteEstimates) not company scoped -> deletes another tenant\'s estimates.',
        'delete' => 'BUG: DELETE estimates/{id}: EstimatesController has no destroy() -> 500 BadMethodCallException.',
    ];

    /** @dataProvider crossOps */
    public function test_cross_tenant_estimate_operation_is_denied(string $op): void
    {
        $hb = $this->actAs($this->b, $this->cb);
        $cb = $this->makeCustomer($hb, $this->cb, 'B cust');
        $idB = $hb->postJson('api/v1/estimates', $this->estimatePayload($this->cb, $cb, 'EST-B-SECRET-1'))->assertSuccessful()->json('data.id');
        $h = $this->h();
        $mine = $this->makeCustomer($h, $this->ca, 'mine');
        $call = [
            'show' => fn () => $h->getJson("api/v1/estimates/$idB"),
            'update' => fn () => $h->putJson("api/v1/estimates/$idB", $this->estimatePayload($this->ca, $mine, 'EST-HIJACK-1')),
            'delete' => fn () => $h->deleteJson("api/v1/estimates/$idB"),
            'status' => fn () => $h->postJson("api/v1/estimates/$idB/status", ['status' => 'SENT']),
            'convert' => fn () => $h->postJson("api/v1/estimates/$idB/convert-to-invoice"),
            'send' => fn () => $h->postJson("api/v1/estimates/$idB/send", ['subject' => 's', 'body' => 'b', 'from' => 'a@example.com', 'to' => 'x@example.com']),
            'send-preview' => fn () => $h->getJson("api/v1/estimates/$idB/send/preview?subject=s&body=b&from=a@example.com&to=x@example.com"),
            'bulk-delete' => fn () => $h->postJson('api/v1/estimates/delete', ['ids' => [$idB]]),
        ][$op];

        $this->knownBug(self::KNOWN, $op, function () use ($call, $op, $idB) {
            $r = $call();
            $this->assertContains($r->status(), [403, 404, 422], "$op as A on B's estimate returned ".$r->status());
            $this->assertStringNotContainsString('EST-B-SECRET-1', $r->getContent());
            $this->assertTrue(Estimate::where('id', $idB)->where('estimate_number', 'EST-B-SECRET-1')->where('status', 'DRAFT')->exists(), 'B estimate modified/deleted');
            $this->assertSame(0, Invoice::where('company_id', $this->ca->id)->count(), 'A got an invoice from B estimate');
        });
    }
}
