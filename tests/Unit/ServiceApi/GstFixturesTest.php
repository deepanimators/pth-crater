<?php

namespace Tests\Unit\ServiceApi;

use Crater\Services\ServiceApi\CreditNoteService;
use Crater\Services\ServiceApi\GstInvoiceCalculator;
use Crater\Services\ServiceApi\ServiceApiException;
use Crater\Support\Gst\PlaceOfSupply;
use Tests\TestCase;

/**
 * The shared fixtures (docs/fixtures/gst-cases.json) are asserted here and in the Hub repository: the same inputs must
 * give the same supply decision, tax split and totals on both sides. Pure functions, no database.
 */
class GstFixturesTest extends TestCase
{
    public function cases(): array
    {
        $file = json_decode(file_get_contents(__DIR__.'/../../../docs/fixtures/gst-cases.json'), true);
        $out = [];
        foreach ($file['cases'] as $case) {
            $out[$case['name']] = [$case, $file['supplier_state']];
        }

        return $out;
    }

    /** @dataProvider cases */
    public function test_fixture(array $case, string $supplierState)
    {
        $supply = PlaceOfSupply::resolve($supplierState, $case['recipient'], $case['place_of_supply']);
        $calc = GstInvoiceCalculator::calculate($case['items'], $supply['supply'], $case['document_type'] === 'BILL_OF_SUPPLY');
        $e = $case['expected'];

        $this->assertSame($e['supply'], $supply['supply'], 'supply decision');
        $this->assertSame($e['sub_total'], $calc['sub_total'], 'sub_total');
        $this->assertSame($e['tax_total'], $calc['tax_total'], 'tax_total');
        $this->assertSame($e['total'], $calc['total'], 'total');
        $this->assertSame($e['taxes'], $calc['taxes'], 'taxes[]');
    }

    public function hubCases(): array
    {
        $file = json_decode(file_get_contents(__DIR__.'/../../../docs/fixtures/gst-cases.json'), true);
        $out = [];
        foreach ($file['hub_cases'] as $case) {
            $out[$case['name']] = [$case];
        }

        return $out;
    }

    /** @dataProvider hubCases */
    public function test_hub_engine_cases(array $case)
    {
        $in = $case['input'];
        $e = $case['expect'];

        if ($in['amount'] < 0) {
            $this->markTestSkipped('the Hub clamps negative amounts before it ever calls Book');
        }

        $export = $e['mode'] === 'export';
        $pos = $export ? '96' : ($in['buyer_state'] ?: '33');
        $recipient = ['gstin' => null, 'state_code' => $export ? null : $pos, 'gst_treatment' => $export ? 'OVERSEAS' : 'UNREGISTERED'];
        $supply = PlaceOfSupply::resolve('33', $recipient, $pos)['supply'];
        $this->assertSame($e['mode'] === 'export' ? 'EXPORT' : strtoupper($e['mode']), $supply, 'supply decision');

        // Book receives the NET value (taxable); Hub export cases are issued as Bill of Supply (no tax)
        $items = [['quantity' => 1, 'unit_price' => $e['taxable'], 'tax_rate_bp' => $in['rate'] * 100]];
        $calc = GstInvoiceCalculator::calculate($items, $supply, $export);

        $by = [];
        foreach ($calc['taxes'] as $t) {
            $by[$t['kind']] = $t['amount'];
        }

        if (! $in['inclusive'] || $case['exclusive_recompute_tax'] === $e['tax']) {
            $this->assertSame($e['tax'], $calc['tax_total'], 'tax');
            $this->assertSame($e['total'], $calc['total'], 'total');
            $this->assertSame($e['cgst'], $by['CGST'] ?? 0, 'cgst');
            $this->assertSame($e['sgst'], $by['SGST'] ?? 0, 'sgst');
            $this->assertSame($e['igst'], $by['IGST'] ?? 0, 'igst');

            return;
        }

        // known rounding gap: Book's recompute differs by one paisa and must ACCEPT the Hub's (customer-paid) figures
        $sent = array_filter(['CGST' => $e['cgst'], 'SGST' => $e['sgst'], 'IGST' => $e['igst']]);
        $ok = GstInvoiceCalculator::reconcile($calc, $sent, $e['taxable'], $e['tax'], $e['total'], $e['total']);
        $this->assertNotNull($ok, 'one paisa gap must be accepted');
        $this->assertSame($e['tax'], $ok['calc']['tax_total']);
        $this->assertSame($e['total'], $ok['calc']['total']);
        $this->assertSame(1, $ok['adjust']);
    }

    public function toleranceCases(): array
    {
        $file = json_decode(file_get_contents(__DIR__.'/../../../docs/fixtures/gst-cases.json'), true);
        $out = [];
        foreach ($file['tolerance_cases'] as $c) {
            $out[$c['name']] = [$c];
        }

        return $out;
    }

    /** @dataProvider toleranceCases */
    public function test_tax_rounding_tolerance(array $c)
    {
        $calc = GstInvoiceCalculator::calculate([['quantity' => 1, 'unit_price' => $c['line'], 'tax_rate_bp' => $c['rate_bp']]], $c['supply'], false);
        $ok = GstInvoiceCalculator::reconcile($calc, $c['sent'], $c['sub_total'], $c['tax_total'], $c['total'], $c['paid_amount']);

        if (! $c['accepted']) {
            $this->assertNull($ok);

            return;
        }

        $this->assertNotNull($ok);
        $stored = [];
        foreach ($ok['calc']['taxes'] as $t) {
            $stored[$t['kind']] = $t['amount'];
        }
        $this->assertSame($c['stored'], $stored);
        $this->assertSame($c['total'], $ok['calc']['total']);
    }

    public function test_odd_basis_points_cannot_split_intra_state()
    {
        $this->expectException(ServiceApiException::class);
        GstInvoiceCalculator::calculate([['quantity' => 1, 'unit_price' => 1000, 'tax_rate_bp' => 1801]], PlaceOfSupply::INTRA, false);
    }

    public function test_taxed_invoice_with_undetermined_supply_is_refused()
    {
        try {
            GstInvoiceCalculator::calculate([['quantity' => 1, 'unit_price' => 1000, 'tax_rate_bp' => 1800]], PlaceOfSupply::UNDETERMINED, false);
            $this->fail('expected place_of_supply_undetermined');
        } catch (ServiceApiException $e) {
            $this->assertSame('place_of_supply_undetermined', $e->errorCode);
        }
    }

    public function test_pro_rata_allocation_always_adds_up_to_the_refunded_amount()
    {
        // invoice of 118000: line 100000 + CGST 9000 + SGST 9000
        $weights = [100000, 9000, 9000];
        foreach ([1, 2, 3, 7, 999, 59000, 117999, 118000] as $amount) {
            $shares = CreditNoteService::allocate($amount, $weights);
            $this->assertSame($amount, array_sum($shares), "amount {$amount}");
            $this->assertSame($shares[1], $shares[2] === $shares[1] ? $shares[2] : $shares[1], 'CGST and SGST stay (almost) equal');
            $this->assertLessThanOrEqual(1, abs($shares[1] - $shares[2]));
        }

        $this->assertSame([100000, 9000, 9000], CreditNoteService::allocate(118000, $weights));
        $this->assertSame([50000, 4500, 4500], CreditNoteService::allocate(59000, $weights));
    }

    public function test_pro_rata_allocation_random_weights()
    {
        mt_srand(7);
        for ($i = 0; $i < 300; $i++) {
            $weights = [mt_rand(0, 500000), mt_rand(0, 90000), mt_rand(0, 90000), mt_rand(1, 1000)];
            $amount = mt_rand(1, array_sum($weights));
            $shares = CreditNoteService::allocate($amount, $weights);
            $this->assertSame($amount, array_sum($shares));
            foreach ($shares as $k => $share) {
                $this->assertGreaterThanOrEqual(0, $share);
                $this->assertLessThanOrEqual($weights[$k], $share, 'a part can never be credited above its own value');
            }
        }
    }
}
