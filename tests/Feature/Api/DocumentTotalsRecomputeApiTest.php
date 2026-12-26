<?php

namespace Tests\Feature\Api;

use Crater\Models\CompanySetting;
use Crater\Models\User;
use Crater\Services\Documents\DocumentTotalsRecomputer;

/**
 * G1 end to end: invoice / estimate create + update through the real controllers with the recompute modes.
 */
class DocumentTotalsRecomputeApiTest extends ApiTestCase
{
    use ApiFixtures;

    private $user;
    private $company;
    private $lines = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::find(1);
        $this->company = $this->user->companies()->first();
        $this->lines = [];
        DocumentTotalsRecomputer::$logger = function ($line) {
            $this->lines[] = $line;
        };
    }

    protected function tearDown(): void
    {
        DocumentTotalsRecomputer::$logger = null;
        parent::tearDown();
    }

    private function mode(string $mode): void
    {
        CompanySetting::setSettings(['totals_recompute' => $mode], $this->company->id);
    }

    /** the web form with tax_per_item = NO: taxes only at document level (the shared fixture also repeats them on the item) */
    private function docLevel(array $payload): array
    {
        $payload['items'][0]['taxes'] = [];
        $payload['items'][0]['tax'] = 0;

        return $payload;
    }

    private function wrong(array $payload): array
    {
        return array_merge($this->docLevel($payload), ['total' => 999999, 'tax' => 7, 'base_total' => 999999]);
    }

    public function test_warn_is_the_default_stores_client_figures_and_logs_the_mismatch(): void
    {
        $h = $this->actAs($this->user, $this->company);
        $c = $this->makeCustomer($h, $this->company, 'Warn Co');
        $tt = $this->makeTaxType($h);
        $num = $this->nextNumber($h, 'invoice', $c);

        $id = $h->postJson('api/v1/invoices', $this->wrong($this->invoicePayload($this->company, $c, $num, 10000, $tt)))->assertOk()
            ->assertJsonPath('data.total', 999999)->json('data.id');

        $this->assertCount(1, $this->lines);
        $log = json_decode(substr($this->lines[0], strlen('TOTALS_RECOMPUTE ')), true);
        $this->assertSame('warn', $log['mode']);
        $this->assertSame($id, $log['document_id']);
        $this->assertSame($num, $log['document_number']);
        $this->assertSame($this->company->id, $log['company_id']);
        $this->assertSame(10500 - 999999, $log['delta']['total']);
        $this->assertSame(10500, $log['server']['total']);
    }

    public function test_enforce_overwrites_totals_on_create_and_update_but_never_the_number(): void
    {
        $this->mode('enforce');
        $h = $this->actAs($this->user, $this->company);
        $c = $this->makeCustomer($h, $this->company, 'Enforce Co');
        $tt = $this->makeTaxType($h);
        $num = $this->nextNumber($h, 'invoice', $c);

        $id = $h->postJson('api/v1/invoices', $this->wrong($this->invoicePayload($this->company, $c, $num, 10000, $tt)))->assertOk()
            ->assertJsonPath('data.total', 10500)->assertJsonPath('data.tax', 500)->assertJsonPath('data.due_amount', 10500)
            ->assertJsonPath('data.invoice_number', $num)->json('data.id');
        $this->assertDatabaseHas('taxes', ['invoice_id' => $id, 'amount' => 500]);

        $payload = $this->invoicePayload($this->company, $c, $num, 20000, $tt);
        $h->putJson("api/v1/invoices/$id", $this->wrong($payload))->assertOk()
            ->assertJsonPath('data.total', 21000)->assertJsonPath('data.tax', 1000)->assertJsonPath('data.invoice_number', $num);
        $this->assertDatabaseHas('invoices', ['id' => $id, 'total' => 21000, 'due_amount' => 21000, 'invoice_number' => $num]);
    }

    public function test_enforce_on_estimates(): void
    {
        $this->mode('enforce');
        $h = $this->actAs($this->user, $this->company);
        $c = $this->makeCustomer($h, $this->company, 'Est Co');
        $tt = $this->makeTaxType($h);
        $num = $this->nextNumber($h, 'estimate', $c);

        $id = $h->postJson('api/v1/estimates', $this->wrong($this->estimatePayload($this->company, $c, $num, 10000, $tt)))->assertSuccessful()
            ->assertJsonPath('data.total', 10500)->assertJsonPath('data.estimate_number', $num)->json('data.id');
        $this->assertDatabaseHas('estimates', ['id' => $id, 'total' => 10500, 'tax' => 500]);

        $h->putJson("api/v1/estimates/$id", $this->wrong($this->estimatePayload($this->company, $c, $num, 30000, $tt)))->assertSuccessful()
            ->assertJsonPath('data.total', 31500);
    }

    public function test_off_changes_nothing_and_logs_nothing(): void
    {
        $this->mode('off');
        $h = $this->actAs($this->user, $this->company);
        $c = $this->makeCustomer($h, $this->company, 'Off Co');
        $num = $this->nextNumber($h, 'invoice', $c);

        $h->postJson('api/v1/invoices', $this->wrong($this->invoicePayload($this->company, $c, $num)))->assertOk()->assertJsonPath('data.total', 999999);
        $this->assertSame([], $this->lines);
    }

    public function test_a_consistent_document_is_not_logged(): void
    {
        $h = $this->actAs($this->user, $this->company);
        $c = $this->makeCustomer($h, $this->company, 'Fine Co');
        $tt = $this->makeTaxType($h);
        $num = $this->nextNumber($h, 'invoice', $c);

        $h->postJson('api/v1/invoices', $this->docLevel($this->invoicePayload($this->company, $c, $num, 10000, $tt)))->assertOk()->assertJsonPath('data.total', 10500);
        $this->assertSame([], $this->lines);
    }

    public function test_recurring_invoice_generator_uses_the_recompute(): void
    {
        $this->mode('enforce');
        $h = $this->actAs($this->user, $this->company);
        $c = $this->makeCustomer($h, $this->company, 'Recurring Co');

        $ri = \Crater\Models\RecurringInvoice::factory()->create([
            'company_id' => $this->company->id, 'customer_id' => $c, 'creator_id' => $this->user->id,
            'sub_total' => 10000, 'discount_type' => 'fixed', 'discount' => 0, 'discount_val' => 0, 'tax' => 0, 'total' => 55555, 'exchange_rate' => 1,
            'tax_per_item' => 'NO', 'discount_per_item' => 'NO',
        ]);
        $ri->items()->create(['company_id' => $this->company->id, 'name' => 'Retainer', 'quantity' => 1, 'price' => 10000, 'discount_type' => 'fixed',
            'discount' => 0, 'discount_val' => 0, 'tax' => 0, 'total' => 10000, 'exchange_rate' => 1, 'base_price' => 10000, 'base_discount_val' => 0, 'base_tax' => 0, 'base_total' => 10000]);

        $ri->createInvoice();

        $inv = \Crater\Models\Invoice::where('recurring_invoice_id', $ri->id)->firstOrFail();
        $this->assertSame(10000, (int) $inv->total, 'the generated invoice carries the server total, not the stale template total');
        $this->assertSame(10000, (int) $inv->due_amount);
    }
}
