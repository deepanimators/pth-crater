<?php

namespace Tests\Unit\Gst;

use Crater\Services\Gst\GstContext;
use Crater\Services\Gst\Gstr1Service;
use Crater\Services\Gst\Gstr3bService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GSTR-1 / GSTR-3B built from invoice fixtures; totals are tied to the ledger journals PostingService would post.
 * sqlite :memory: only.
 */
class GstReportsTest extends TestCase
{
    use BuildsGstFixtures;

    protected $g;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->buildSchema();
        $this->g = $this->seedScenario();
    }

    private function r1(): array
    {
        return (new Gstr1Service(GstContext::for(1)))->build('2026-12-01', '2026-12-31');
    }

    public function test_context_resolves_supplier_from_company()
    {
        $ctx = GstContext::for(1);
        $this->assertSame('33', $ctx->stateCode);
        $this->assertSame($this->gstin('33', 'AAACT1234F'), $ctx->gstin);
    }

    public function test_b2b_intra_and_inter()
    {
        $d = $this->r1();

        $this->assertEqualsCanonicalizing([$this->g['inter'], $this->g['intra']], array_keys($d['b2b']));

        $intra = $d['b2b'][$this->g['intra']][0];
        $this->assertSame('INTRA', $intra['supply']);
        $this->assertSame('33', $intra['pos']);
        $this->assertSame(100000, $intra['lines'][0]['taxable']);
        $this->assertSame(18.0, $intra['lines'][0]['rate']);
        $this->assertSame([9000, 9000, 0], [$intra['lines'][0]['camt'], $intra['lines'][0]['samt'], $intra['lines'][0]['iamt']]);

        $inter = $d['b2b'][$this->g['inter']][0];
        $this->assertSame('INTER', $inter['supply']);
        $this->assertSame('27', $inter['pos']);
        $this->assertCount(2, $inter['lines']);
        $this->assertSame([200000, 18.0, 36000], [$inter['lines'][0]['taxable'], $inter['lines'][0]['rate'], $inter['lines'][0]['iamt']]);
        $this->assertSame([100000, 5.0, 5000], [$inter['lines'][1]['taxable'], $inter['lines'][1]['rate'], $inter['lines'][1]['iamt']]);
        $this->assertSame(341000, $inter['total']);
    }

    public function test_b2cl_b2cs_exports_and_nil()
    {
        $d = $this->r1();

        // B2CL: only the inter-state unregistered invoice above the threshold
        $this->assertSame(['07'], array_keys($d['b2cl']));
        $this->assertSame(23600000, $d['b2cl']['07'][0]['total']);

        // B2CS grouped by supply type / pos / rate
        $keys = array_map(function ($r) {
            return $r['sply_ty'].'|'.$r['pos'].'|'.$r['rate'];
        }, $d['b2cs']);
        sort($keys);
        $this->assertSame(['INTER|29|18', 'INTRA|33|5'], $keys);
        $intra = collect($d['b2cs'])->firstWhere('sply_ty', 'INTRA');
        // invoice level discount 150.00 allocated pro rata over two lines: taxable = 1500 - 150 = 1350.00
        $this->assertSame(135000, $intra['taxable']);
        $this->assertSame([3375, 3375], [$intra['camt'], $intra['samt']]);

        // export without payment of tax
        $this->assertCount(1, $d['exp']);
        $this->assertSame('INV-000005/12/2026', $d['exp'][0]['number']);
        $this->assertSame(0, $d['exp'][0]['lines'][0]['iamt']);

        // nil/exempt table: bill of supply to registered person in same state, reported as exempt
        $this->assertSame([['sply_ty' => 'INTRAB2B', 'nil_amt' => 0, 'expt_amt' => 30000, 'ngsup_amt' => 0]], $d['nil']);

        // drafts and other periods never appear
        $numbers = collect($d['b2b'])->flatten(1)->pluck('number')->all();
        $this->assertNotContains('INV-000007/12/2026', $numbers);
        $this->assertNotContains('INV-000009/01/2027', $numbers);
    }

    public function test_hsn_summary()
    {
        $d = $this->r1();
        $hsn = collect($d['hsn'])->keyBy(function ($h) {
            return $h['hsn_sc'].'|'.number_format($h['rate'], 2);
        });

        $this->assertTrue($hsn->has('998311|18.00'));
        $this->assertSame(150000, $hsn['998311|18.00']['taxable']);           // INV-1 (1000.00) + INV-3 (500.00)
        $this->assertSame(9000 + 9000 + 9000, $hsn['998311|18.00']['camt'] + $hsn['998311|18.00']['samt'] + $hsn['998311|18.00']['iamt']);
        $this->assertSame(135000 * 0 + 90000, $hsn['1001|5.00']['taxable']);   // 100000 * 135000/150000
        $this->assertSame(45000, $hsn['1002|5.00']['taxable']);
        $this->assertSame(30000, $hsn['9999|0.00']['taxable']);                // nil lines are in the HSN table too
    }

    public function test_totals_tie_to_the_ledger()
    {
        $ctx = GstContext::for(1);
        $rec = (new Gstr3bService($ctx))->reconcile('2026-12-01', '2026-12-31');

        $this->assertTrue($rec['tied'], json_encode($rec));
        $this->assertSame(21615000, $rec['report']['sales']);
        $this->assertSame($rec['ledger']['sales'], $rec['report']['sales']);
        $this->assertSame([12375, 12375, 3650000], [$rec['ledger']['camt'], $rec['ledger']['samt'], $rec['ledger']['iamt']]);
        $this->assertSame($rec['ledger'], array_intersect_key($rec['ledger'], $rec['report']));

        // and GSTR-1 itself (taxed invoices only) agrees with the 3B tax numbers
        $r1 = $this->r1();
        $this->assertSame(12375, $r1['totals']['camt']);
        $this->assertSame(3650000, $r1['totals']['iamt']);
    }

    public function test_gstr3b_sections()
    {
        $b = (new Gstr3bService(GstContext::for(1)))->build('2026-12-01', '2026-12-31');

        $this->assertSame(20585000, $b['outward_taxable']['txval']);          // A+B+C+D+H, no export, no nil
        $this->assertSame([12375, 12375, 3650000], [$b['outward_taxable']['camt'], $b['outward_taxable']['samt'], $b['outward_taxable']['iamt']]);
        $this->assertSame(1000000, $b['zero_rated']['txval']);
        $this->assertSame(30000, $b['nil_exempt']['txval']);

        $unreg = collect($b['inter_state_unregistered'])->keyBy('pos');
        $this->assertSame([50000, 9000], [$unreg['29']['txval'], $unreg['29']['iamt']]);
        $this->assertSame([20000000, 3600000], [$unreg['07']['txval'], $unreg['07']['iamt']]);

        $this->assertSame(3650000, $b['liability']['iamt']['net_payable']);
        $this->assertSame('none', $b['itc']['source']);                        // no purchases tables in this fixture
    }

    public function test_portal_json_shape()
    {
        $svc = new Gstr1Service(GstContext::for(1));
        $json = $svc->toPortalJson($svc->build('2026-12-01', '2026-12-31'));

        $this->assertSame('122026', $json['fp']);
        $this->assertSame($this->gstin('33', 'AAACT1234F'), $json['gstin']);

        $b2b = collect($json['b2b'])->keyBy('ctin');
        $inv = $b2b[$this->g['intra']]['inv'][0];
        $this->assertSame(['inum' => 'INV-000001/12/26', 'idt' => '05-12-2026', 'val' => 1180.0, 'pos' => '33', 'rchrg' => 'N', 'inv_typ' => 'R'], array_diff_key($inv, ['itms' => 1]));
        $this->assertSame(['txval' => 1000.0, 'rt' => 18.0, 'iamt' => 0.0, 'camt' => 90.0, 'samt' => 90.0, 'csamt' => 0.0], $inv['itms'][0]['itm_det']);

        $this->assertSame('07', $json['b2cl'][0]['pos']);
        $this->assertSame('WOPAY', $json['exp'][0]['exp_typ']);
        $this->assertSame('INTRAB2B', $json['nil']['inv'][0]['sply_ty']);
        $this->assertSame(300.0, collect($json['hsn']['data'])->firstWhere('hsn_sc', '9999')['txval']);

        $b3 = new Gstr3bService(GstContext::for(1));
        $j3 = $b3->toPortalJson($b3->build('2026-12-01', '2026-12-31'));
        $this->assertSame('122026', $j3['ret_period']);
        $this->assertSame(205850.0, $j3['sup_details']['osup_det']['txval']);
        $this->assertSame(36500.0, $j3['sup_details']['osup_det']['iamt']);
        $this->assertSame(10000.0, $j3['sup_details']['osup_zero']['txval']);
        $this->assertSame('07', collect($j3['inter_sup']['unreg_details'])->firstWhere('pos', '07')['pos']);
    }

    public function test_portal_invoice_number_limit()
    {
        $this->assertSame('INV-000325/12/26', Gstr1Service::portalInvoiceNumber('INV-000325/12/2026'));
        $this->assertSame('BOS-000325/12/26', Gstr1Service::portalInvoiceNumber('BOS-000325/12/2026'));
        $this->assertSame('INV-1/12/2026', Gstr1Service::portalInvoiceNumber('INV-1/12/2026'));
        $this->assertSame(16, strlen(Gstr1Service::portalInvoiceNumber('VERYLONGPREFIX-0000000001')));
        $this->assertContains('invoice_number_shortened_for_portal', array_column($this->r1()['warnings'], 'code'));
    }

    public function test_tax_charged_differs_from_place_of_supply_is_flagged_not_changed()
    {
        // manual tax types: IGST charged on an intra-state customer
        $this->invoice(20, 'INV-000020/12/2026', '2026-12-20', 7, [['Odd', 1, 10000, 0, '1001']], [['IGST 18%', 18, 1800]]);

        $d = $this->r1();
        $w = collect($d['warnings'])->firstWhere('invoice', 'INV-000020/12/2026');
        $this->assertSame('tax_type_differs_from_place_of_supply', $w['code']);
        $this->assertSame(1800, collect($d['b2cs'])->where('sply_ty', 'INTER')->where('pos', '33')->first()['iamt']);   // reported as charged
    }
}
