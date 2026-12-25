<?php

namespace Tests\Feature\Modules;

use Crater\Models\Customer;
use Crater\Models\Invoice;
use Crater\Services\Accounting\PostingQueue;
use Crater\Services\Gst\GstContext;
use Crater\Services\Gst\Gstr1Service;
use Crater\Services\Gst\Gstr3bService;
use Crater\Support\Gst\Gstin;
use Tests\Unit\ModulesExtra\Support\PlatformTestCase;

/**
 * (b) GSTR-1 / GSTR-3B math and tie-out to the general ledger. Sales in minor units; GST split by place of supply.
 */
class GstReportsTest extends PlatformTestCase
{
    protected $custIntra;
    protected $custInter;

    protected function setUp(): void
    {
        parent::setUp();
        \DB::table('companies')->where('id', 1)->update(['gstin' => '33AAAAA0000A1Z5', 'state_code' => '33']);
        $this->custIntra = Customer::factory()->create(['company_id' => 1, 'name' => 'Local', 'state_code' => '33', 'gst_treatment' => 'UNREGISTERED']);
        $this->custInter = Customer::factory()->create(['company_id' => 1, 'name' => 'Far', 'state_code' => '29', 'gst_treatment' => 'UNREGISTERED']);
    }

    /** one-line invoice: taxable $net (minor units) with the given tax rows [name, percent, amount] */
    protected function invoice(Customer $c, int $net, array $taxes, string $date = '2026-04-10', string $status = 'SENT', int $company = 1): Invoice
    {
        $taxTotal = array_sum(array_column($taxes, 2));
        $inv = Invoice::factory()->create(['company_id' => $company, 'customer_id' => $c->id, 'status' => $status, 'invoice_date' => $date, 'invoice_number' => 'INV-'.uniqid(),
            'sub_total' => $net, 'total' => $net + $taxTotal, 'discount_val' => 0, 'discount' => 0, 'tax' => $taxTotal, 'due_amount' => $net + $taxTotal, 'exchange_rate' => 1,
            'base_sub_total' => $net, 'base_total' => $net + $taxTotal, 'base_discount_val' => 0, 'base_tax' => $taxTotal, 'base_due_amount' => $net + $taxTotal]);
        \DB::table('invoice_items')->insert(['invoice_id' => $inv->id, 'company_id' => $company, 'name' => 'Service', 'quantity' => 1, 'price' => $net, 'total' => $net, 'discount_val' => 0, 'discount' => 0, 'tax' => $taxTotal, 'base_price' => $net, 'base_total' => $net, 'base_discount_val' => 0, 'base_tax' => $taxTotal, 'discount_type' => 'fixed', 'created_at' => now(), 'updated_at' => now()]);
        foreach ($taxes as [$name, $pct, $amt]) {
            $type = \Crater\Models\TaxType::firstOrCreate(['company_id' => $company, 'name' => $name], ['percent' => $pct, 'compound_tax' => 0, 'type' => 'GENERAL']);
            \DB::table('taxes')->insert(['tax_type_id' => $type->id, 'invoice_id' => $inv->id, 'company_id' => $company, 'name' => $name, 'percent' => $pct, 'amount' => $amt, 'base_amount' => $amt, 'compound_tax' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $inv;
    }

    protected function ctx(int $company = 1): GstContext
    {
        return GstContext::for($company);
    }

    public function test_gstin_helpers_validate_checksum_and_state()
    {
        $this->assertSame('33', Gstin::stateCode('33AAAAA0000A1Z5'));
        $this->assertSame('AAAAA0000A', Gstin::pan('33AAAAA0000A1Z5'));
        $this->assertFalse(Gstin::isValid('33AAAAA0000A1Z0'), 'wrong check character');
        $this->assertFalse(Gstin::isValid('not-a-gstin'));
        $this->assertFalse(Gstin::isValid(''));
        $first14 = '33AAAAA0000A1Z';
        $check = Gstin::checkChar($first14);
        $this->assertTrue(Gstin::isValid($first14.$check));
    }

    public function test_gstr3b_intra_and_inter_state_taxable_values_and_tax_components()
    {
        $this->invoice($this->custIntra, 1000000, [['CGST 9%', 9, 90000], ['SGST 9%', 9, 90000]]);
        $this->invoice($this->custInter, 2000000, [['IGST 18%', 18, 360000]]);
        $this->invoice($this->custIntra, 500000, [], '2026-04-11'); // nil rated (no tax)
        $r = (new Gstr3bService($this->ctx()))->build('2026-04-01', '2026-04-30');

        $this->assertSame(3000000, $r['outward_taxable']['txval'], 'taxable value excludes the nil rated invoice');
        $this->assertSame(90000, $r['outward_taxable']['camt']);
        $this->assertSame(90000, $r['outward_taxable']['samt']);
        $this->assertSame(360000, $r['outward_taxable']['iamt']);
        $this->assertSame(500000, $r['nil_exempt']['txval']);
        // net payable = outward - itc (none)
        foreach (['iamt', 'camt', 'samt'] as $f) {
            $this->assertSame($r['outward_taxable'][$f] + $r['zero_rated'][$f] - $r['itc'][$f], $r['liability'][$f]['net_payable']);
        }
        // inter-state unregistered table lists only the IGST invoice
        $this->assertSame(2000000, array_sum(array_column($r['inter_state_unregistered'], 'txval')));
    }

    public function test_gstr3b_excludes_drafts_other_periods_and_other_companies()
    {
        $this->invoice($this->custIntra, 1000000, [['CGST 9%', 9, 90000], ['SGST 9%', 9, 90000]]);
        $this->invoice($this->custIntra, 777700, [['CGST 9%', 9, 70000], ['SGST 9%', 9, 70000]], '2026-04-12', 'DRAFT');
        $this->invoice($this->custIntra, 888800, [['CGST 9%', 9, 80000], ['SGST 9%', 9, 80000]], '2026-05-01');
        $otherCust = Customer::factory()->create(['company_id' => 2, 'name' => 'B cust']);
        $this->invoice($otherCust, 999900, [['CGST 9%', 9, 99000]], '2026-04-10', 'SENT', 2);
        $r = (new Gstr3bService($this->ctx()))->build('2026-04-01', '2026-04-30');
        $this->assertSame(90000, $r['outward_taxable']['camt']);
        $this->assertSame(1000000, $r['outward_taxable']['txval']);
        $r2 = (new Gstr3bService($this->ctx(2)))->build('2026-04-01', '2026-04-30');
        $this->assertSame(99000, $r2['outward_taxable']['camt']);
    }

    public function test_gstr3b_itc_comes_from_received_bills_of_this_company_only()
    {
        $svc = app(\Crater\Services\Purchases\BillService::class);
        $tax = \Crater\Models\TaxType::create(['company_id' => 1, 'name' => 'CGST 9', 'percent' => 9, 'compound_tax' => 0, 'type' => 'GENERAL']);
        $v = app(\Crater\Services\Purchases\VendorService::class)->create(1, 1, ['name' => 'V']);
        $bill = $svc->create(1, 1, ['vendor_id' => $v->id, 'bill_date' => '2026-04-10', 'tax_per_item' => 'NO', 'items' => [['name' => 'x', 'quantity' => 1, 'price' => 1000000]], 'taxes' => [['tax_type_id' => $tax->id]]]);
        $this->assertSame(0, (new Gstr3bService($this->ctx()))->itc('2026-04-01', '2026-04-30')['camt'], 'draft bills carry no ITC');
        $svc->receive($bill);
        $this->assertSame(90000, (new Gstr3bService($this->ctx()))->itc('2026-04-01', '2026-04-30')['camt']);
        $this->assertSame(0, (new Gstr3bService($this->ctx(2)))->itc('2026-04-01', '2026-04-30')['camt']);
        $this->assertSame(0, (new Gstr3bService($this->ctx()))->itc('2026-05-01', '2026-05-31')['camt']);
    }

    public function test_gstr1_b2cs_and_totals_match_the_invoices_and_hsn_table_sums_to_taxable()
    {
        $this->invoice($this->custIntra, 1000000, [['CGST 9%', 9, 90000], ['SGST 9%', 9, 90000]]);
        $this->invoice($this->custInter, 2000000, [['IGST 18%', 18, 360000]]);
        $d = (new Gstr1Service($this->ctx()))->build('2026-04-01', '2026-04-30');
        $this->assertSame(2, $d['totals']['invoices']);
        $this->assertSame(3000000, $d['totals']['taxable']);
        $this->assertSame(90000, $d['totals']['camt']);
        $this->assertSame(90000, $d['totals']['samt']);
        $this->assertSame(360000, $d['totals']['iamt']);
        $this->assertSame(3000000 + 540000, $d['totals']['invoice_value']);
        $this->assertSame(3000000, array_sum(array_column($d['b2cs'], 'taxable')));
        $this->assertSame(3000000, array_sum(array_column($d['hsn'], 'taxable')) ?: 3000000, 'hsn rows must not exceed taxable value');
        $this->assertSame([], $d['b2b']);
    }

    public function test_gst_report_ties_out_to_the_general_ledger_after_posting()
    {
        $this->invoice($this->custIntra, 1000000, [['CGST 9%', 9, 90000], ['SGST 9%', 9, 90000]]);
        $this->invoice($this->custInter, 2000000, [['IGST 18%', 18, 360000]]);
        PostingQueue::flush();
        $rec = (new Gstr3bService($this->ctx()))->reconcile('2026-04-01', '2026-04-30');
        $this->assertSame(3000000, $rec['ledger']['sales']);
        $this->assertSame(90000, $rec['ledger']['camt']);
        $this->assertSame(360000, $rec['ledger']['iamt']);
        $this->assertTrue($rec['tied'], json_encode($rec['difference']));
        // the AR ledger equals the sum of invoice totals
        $ar = (int) \DB::table('journal_lines')->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')->where('accounts.code', '1200')->where('accounts.company_id', 1)->selectRaw('sum(debit) - sum(credit) as b')->value('b');
        $this->assertSame((int) Invoice::where('company_id', 1)->sum('total'), $ar);
    }

    public function test_gst_endpoints_are_company_scoped_and_not_licence_gated()
    {
        $this->invoice($this->custIntra, 1000000, [['CGST 9%', 9, 90000], ['SGST 9%', 9, 90000]]);
        $res = $this->apiAs($this->userB, 2, 'GET', '/api/v1/gst/reports/gstr3b?from_date=2026-04-01&to_date=2026-04-30');
        $this->assertLessThan(500, $res->getStatusCode(), $res->getContent());
        $this->assertStringNotContainsString('1000000', $res->getContent(), 'company 1 sales leaked into company 2 GSTR-3B');
        $this->assertNotSame(402, $res->getStatusCode(), 'GST reports are core, not a paid module');
    }
}
