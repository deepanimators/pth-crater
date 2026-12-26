<?php

namespace Tests\Unit\Gst;

use Crater\Models\CompanySetting;
use Crater\Services\Documents\DocumentTotalsRecomputer as R;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * G1: server-side recompute of invoice/estimate totals. sqlite :memory: only (hand-built schema, no production DB).
 */
class DocumentTotalsRecomputerTest extends TestCase
{
    use BuildsGstFixtures;

    private $logged = [];
    private $cgst;
    private $sgst;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->buildSchema();
        Schema::create('tax_types', function ($t) {
            $t->increments('id');
            $t->string('name');
            $t->decimal('percent', 10, 4)->default(0);
            $t->boolean('compound_tax')->default(false);
            $t->integer('company_id');
            $t->string('type')->nullable();
            $t->timestamps();
        });
        Schema::create('currencies', function ($t) {
            $t->increments('id');
            $t->string('name')->nullable();
            $t->string('code')->nullable();
        });
        $this->cgst = DB::table('tax_types')->insertGetId(['name' => 'CGST', 'percent' => 9, 'company_id' => 1, 'compound_tax' => 0]);
        $this->sgst = DB::table('tax_types')->insertGetId(['name' => 'SGST', 'percent' => 9, 'company_id' => 1, 'compound_tax' => 0]);
        $this->customer(1, 'Regular Buyer');
        $this->customer(2, 'BoS Buyer', ['document_type' => 'BILL_OF_SUPPLY']);
        request()->headers->set('company', '1');
        $this->logged = [];
        R::$logger = function ($line) {
            $this->logged[] = $line;
        };
    }

    protected function tearDown(): void
    {
        R::$logger = null;
        parent::tearDown();
    }

    private function mode(string $mode): void
    {
        CompanySetting::setSettings(['totals_recompute' => $mode], 1);
    }

    /** 2 x 333.33 + 1.5 x 99.99 line, 10% document discount, per-item CGST+SGST 9%; client figures deliberately wrong */
    private function payload(array $dataOver = [], int $customer = 1): array
    {
        $tax = function ($id, $name, $amount) {
            return ['tax_type_id' => $id, 'name' => $name, 'percent' => 9, 'compound_tax' => 0, 'amount' => $amount];
        };
        $items = [
            ['name' => 'A', 'quantity' => 2, 'price' => 33333, 'discount_type' => 'fixed', 'discount' => 0, 'discount_val' => 0, 'total' => 66666, 'tax' => 12000,
                'taxes' => [$tax($this->cgst, 'CGST', 6000), $tax($this->sgst, 'SGST', 6000)]],
            ['name' => 'B', 'quantity' => 1.5, 'price' => 9999, 'discount_type' => 'fixed', 'discount' => 0, 'discount_val' => 0, 'total' => 14999, 'tax' => 2700,
                'taxes' => [$tax($this->cgst, 'CGST', 1350), $tax($this->sgst, 'SGST', 1350)]],
        ];
        $data = $dataOver + [
            'customer_id' => $customer, 'company_id' => 1, 'exchange_rate' => 1,
            'discount_type' => 'percentage', 'discount' => 10, 'discount_val' => 8166, 'sub_total' => 81665, 'tax' => 14700, 'total' => 88199, 'due_amount' => 88199,
            'base_total' => 88199, 'base_sub_total' => 81665, 'base_tax' => 14700, 'base_discount_val' => 8166, 'base_due_amount' => 88199,
        ];

        return [$data, $items];
    }

    /** what a correct client would send for payload(): computed by hand below, see test_the_correct_figures */
    private const SUB = 81665;     // 66666 + round(1.5*9999 = 14998.5 -> 14999) = 81665
    private const DISC = 8167;     // round(81665 * 10 / 100 = 8166.5) = 8167
    // net 73498 apportioned: line A round(66666*73498/81665) = 59998 (59997.9..), line B 13500; CGST/SGST 9% each

    public function test_the_correct_figures_are_what_the_recomputer_computes(): void
    {
        [$data, $items] = $this->payload();
        $c = R::compute(1, $data, $items, []);

        $this->assertSame(self::SUB, $c['sub_total']);
        $this->assertSame(self::DISC, $c['discount_val']);
        $net = self::SUB - self::DISC;
        $this->assertSame($net + $c['tax'], $c['total']);
        $bases = [(int) round(66666 * $net / self::SUB), $net - (int) round(66666 * $net / self::SUB)];
        $this->assertSame((int) round($bases[0] * 9 / 100) * 2 + (int) round($bases[1] * 9 / 100) * 2, $c['tax']);
        $this->assertSame((int) round($bases[0] * 9 / 100), $c['items'][0]['taxes'][0]['amount']);
        $this->assertSame((int) round($bases[0] * 9 / 100), $c['items'][0]['taxes'][1]['amount'], 'CGST and SGST round on their own');
    }

    public function test_off_changes_and_logs_nothing(): void
    {
        $this->mode('off');
        [$data, $items] = $this->payload();
        $r = R::apply('invoice', 1, $data, $items, [], ['create' => true]);

        $this->assertSame('off', $r['mode']);
        $this->assertSame($data, $r['data']);
        $this->assertSame($items, $r['items']);
        $this->assertNull($r['mismatch']);
    }

    public function test_warn_keeps_the_client_figures_and_logs_a_structured_mismatch(): void
    {
        $this->mode('warn');
        [$data, $items] = $this->payload();
        $r = R::apply('invoice', 1, $data, $items, [], ['create' => true, 'source' => 'public_api']);

        $this->assertSame($data, $r['data'], 'warn never rewrites');
        $this->assertSame($items, $r['items']);
        $this->assertSame('totals_differ', $r['mismatch']['reason']);
        $this->assertSame(self::DISC - 8166, $r['mismatch']['delta']['discount_val']);

        R::report($r, (object) ['id' => 77, 'invoice_number' => 'INV-000077/12/2026'], 1);
        $this->assertCount(1, $this->logged);
        $this->assertStringStartsWith('TOTALS_RECOMPUTE ', $this->logged[0]);
        $log = json_decode(substr($this->logged[0], strlen('TOTALS_RECOMPUTE ')), true);
        $this->assertSame(['totals_mismatch', 'warn', false, 'invoice', 'public_api', 1, 77, 'INV-000077/12/2026'],
            [$log['event'], $log['mode'], $log['applied'], $log['kind'], $log['source'], $log['company_id'], $log['document_id'], $log['document_number']]);
        $this->assertArrayHasKey('client', $log);
        $this->assertArrayHasKey('server', $log);
        $this->assertArrayHasKey('delta', $log);
    }

    public function test_a_correct_document_is_silent_in_warn_and_enforce(): void
    {
        foreach (['warn', 'enforce'] as $mode) {
            $this->mode($mode);
            [$data, $items] = $this->payload();
            $first = R::apply('invoice', 1, $data, $items, [], ['create' => true]);
            // feed the server figures back as the client figures
            $second = R::apply('invoice', 1, $first['data'], $first['items'], [], ['create' => true]);
            if ($mode === 'enforce') {
                $this->assertNull($second['mismatch'], 'enforce output is a fixed point');
                $this->assertSame($first['data'], $second['data']);
            }
        }
        $this->assertSame([], $this->logged);
    }

    public function test_enforce_overwrites_totals_items_taxes_and_due_amount(): void
    {
        $this->mode('enforce');
        [$data, $items] = $this->payload(['exchange_rate' => 2]);
        $r = R::apply('invoice', 1, $data, $items, [], ['create' => true]);

        $net = self::SUB - self::DISC;
        $a = (int) round(66666 * $net / self::SUB);
        $b = $net - $a;
        $tax = 2 * (int) round($a * 9 / 100) + 2 * (int) round($b * 9 / 100);

        $this->assertSame(self::SUB, $r['data']['sub_total']);
        $this->assertSame(self::DISC, $r['data']['discount_val']);
        $this->assertSame($tax, $r['data']['tax']);
        $this->assertSame($net + $tax, $r['data']['total']);
        $this->assertSame($net + $tax, $r['data']['due_amount'], 'create: due follows the server total');
        $this->assertSame(($net + $tax) * 2, $r['data']['base_total'], 'base_* follow the exchange rate');
        $this->assertSame(66666, $r['items'][0]['total']);
        $this->assertSame((int) round($a * 9 / 100), $r['items'][0]['taxes'][0]['amount']);
        $this->assertSame($this->cgst, $r['items'][0]['taxes'][0]['tax_type_id'], 'client ids are kept');
        $this->assertSame('totals_differ', $r['mismatch']['reason']);

        R::report($r, (object) ['id' => 5, 'invoice_number' => 'INV-5'], 1);
        $this->assertTrue(json_decode(substr($this->logged[0], 17), true)['applied']);
    }

    public function test_update_does_not_touch_due_amount(): void
    {
        $this->mode('enforce');
        [$data, $items] = $this->payload();
        $r = R::apply('invoice', 1, $data, $items, [], []);   // no 'create'
        $this->assertSame(88199, $r['data']['due_amount']);
    }

    public function test_document_level_taxes_are_recomputed_per_ledger(): void
    {
        $this->mode('enforce');
        $items = [['name' => 'A', 'quantity' => 1, 'price' => 105, 'discount_type' => 'fixed', 'discount' => 0, 'discount_val' => 0, 'total' => 105, 'tax' => 0]];
        $taxes = [
            ['tax_type_id' => $this->cgst, 'name' => 'CGST', 'percent' => 9, 'compound_tax' => 0, 'amount' => 1],
            ['tax_type_id' => $this->sgst, 'name' => 'SGST', 'percent' => 9, 'compound_tax' => 0, 'amount' => 1],
        ];
        $data = ['customer_id' => 1, 'company_id' => 1, 'exchange_rate' => 1, 'discount_type' => 'fixed', 'discount' => 0, 'discount_val' => 0, 'sub_total' => 105, 'tax' => 2, 'total' => 107];
        $r = R::apply('estimate', 1, $data, $items, $taxes, []);

        // 105 x 9% = 9.45 -> 9 each (Tally: every ledger rounds on its own)
        $this->assertSame([9, 9], array_column($r['taxes'], 'amount'));
        $this->assertSame(18, $r['data']['tax']);
        $this->assertSame(123, $r['data']['total']);
    }

    public function test_bill_of_supply_never_carries_tax(): void
    {
        $this->mode('enforce');
        [$data, $items] = $this->payload([], 2);
        $r = R::apply('invoice', 1, $data, $items, [], ['create' => true]);

        $this->assertSame(0, $r['data']['tax']);
        $this->assertSame(self::SUB - self::DISC, $r['data']['total']);
        $this->assertSame([], $r['items'][0]['taxes']);
        $this->assertSame(0, $r['items'][0]['tax']);
    }

    public function test_fixed_item_and_document_discounts_are_major_units_like_the_forms_send_them(): void
    {
        $this->mode('enforce');
        $items = [['name' => 'A', 'quantity' => 1, 'price' => 100000, 'discount_type' => 'fixed', 'discount' => 100, 'discount_val' => 10000, 'total' => 90000, 'tax' => 0, 'taxes' => []]];
        $data = ['customer_id' => 1, 'company_id' => 1, 'exchange_rate' => 1, 'discount_type' => 'fixed', 'discount' => 50, 'discount_val' => 5000, 'sub_total' => 90000, 'tax' => 0, 'total' => 85000];
        $r = R::apply('invoice', 1, $data, $items, [], []);

        $this->assertNull($r['mismatch'], json_encode($r['mismatch']));
        $this->assertSame(85000, $r['data']['total']);
    }

    public function test_mixed_item_and_document_taxes_are_reported_but_never_rewritten(): void
    {
        $this->mode('enforce');
        [$data, $items] = $this->payload();
        $taxes = [['tax_type_id' => $this->cgst, 'name' => 'CGST', 'percent' => 9, 'amount' => 1]];
        $r = R::apply('invoice', 1, $data, $items, $taxes, []);

        $this->assertSame('mixed_item_and_document_taxes', $r['mismatch']['reason']);
        $this->assertSame($data, $r['data']);
        $this->assertSame($items, $r['items']);
    }

    public function test_the_recompute_can_never_fail_a_save(): void
    {
        $this->mode('enforce');
        [$data] = $this->payload();
        $r = R::apply('invoice', 1, $data, ['not-an-item-array'], [], []);

        $this->assertSame($data, $r['data']);
        $this->assertSame('recompute_failed', $r['mismatch']['reason']);
        R::report($r, (object) ['id' => 1], 1);
        $this->assertCount(1, $this->logged);
    }

    public function test_service_api_is_never_enforced(): void
    {
        $this->mode('enforce');
        [$data, $items] = $this->payload();
        $r = R::apply('invoice', 1, $data, $items, [], ['never_enforce' => true, 'source' => 'service_api']);

        $this->assertSame('warn', $r['mode']);
        $this->assertSame($data, $r['data']);
        $this->assertSame('totals_differ', $r['mismatch']['reason']);
    }

    public function test_mode_resolution_company_setting_then_env_config_then_warn(): void
    {
        config(['gst.totals_recompute' => 'enforce']);
        $this->assertSame('enforce', R::mode(1));
        $this->mode('off');
        $this->assertSame('off', R::mode(1), 'company setting wins');
        $this->mode('banana');
        $this->assertSame('enforce', R::mode(1), 'an invalid company value is ignored in favour of the env/config value');
        config(['gst.totals_recompute' => 'nonsense']);
        $this->assertSame('warn', R::mode(1), 'anything unknown is warn');
    }
}
