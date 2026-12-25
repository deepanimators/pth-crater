<?php

namespace Tests\Unit\Generated;

use Crater\Models\CompanySetting;
use Crater\Models\Customer;
use Crater\Models\Invoice;
use Crater\Services\Purchases\BillCalculator;
use Crater\Services\Purchases\PurchaseNumbers;
use Crater\Services\SerialNumberFormatter;
use Crater\Services\Tax\TaxDeductionService;
use Tests\Support\SqliteTestCase;

/** Covers SerialNumberFormatter, PurchaseNumbers, BillCalculator, TaxDeductionService */
class ServicesNumberingAndTaxTest extends SqliteTestCase
{
    // ---- SerialNumberFormatter -------------------------------------------------
    public function test_placeholders_parse_and_ignore_unknown(): void
    {
        $p = SerialNumberFormatter::getPlaceholders('{{SERIES:INV}}{{DELIMITER:-}}{{SEQUENCE:6}}{{BOGUS:1}}{{DATE_FORMAT:m}}');
        $this->assertSame(['SERIES', 'DELIMITER', 'SEQUENCE', 'DATE_FORMAT'], $p->pluck('name')->all());
        $this->assertSame(['INV', '-', '6', 'm'], $p->pluck('value')->all());
        $this->assertCount(0, SerialNumberFormatter::getPlaceholders('plain text'));
    }

    private function seedInvoice(int $company, int $seq, int $customer = 1, int $custSeq = 1): void
    {
        $this->row('invoices', ['company_id' => $company, 'sequence_number' => $seq, 'customer_id' => $customer,
            'customer_sequence_number' => $custSeq, 'invoice_number' => 'INV-'.$seq]);
    }

    public function test_next_number_invoice_format_and_company_scoped_sequence(): void
    {
        CompanySetting::setSettings(['invoice_number_format' => '{{SERIES:INV}}{{DELIMITER:-}}{{SEQUENCE:6}}{{DELIMITER:/}}{{DATE_FORMAT:m}}{{DELIMITER:/}}{{DATE_FORMAT:Y}}'], 1);
        $fmt = fn ($c) => (new SerialNumberFormatter())->setModel(new Invoice())->setCompany($c)->getNextNumber();
        $suffix = '/'.date('m').'/'.date('Y');
        $this->assertSame('INV-000001'.$suffix, $fmt(1));
        $this->seedInvoice(1, 324);
        $this->seedInvoice(2, 999); // other tenant must not leak into company 1
        $this->assertSame('INV-000325'.$suffix, $fmt(1));
    }

    public function test_bill_of_supply_customer_uses_bos_format_and_shares_sequence(): void
    {
        CompanySetting::setSettings([
            'invoice_number_format' => '{{SERIES:INV}}{{DELIMITER:-}}{{SEQUENCE:6}}',
            'bill_of_supply_number_format' => '{{SERIES:BOS}}{{DELIMITER:-}}{{SEQUENCE:6}}',
        ], 1);
        $bos = $this->row('customers', ['company_id' => 1, 'name' => 'B', 'document_type' => Customer::DOCUMENT_TYPE_BILL_OF_SUPPLY]);
        $inv = $this->row('customers', ['company_id' => 1, 'name' => 'I', 'document_type' => Customer::DOCUMENT_TYPE_INVOICE]);
        $this->seedInvoice(1, 324, $inv);
        $f = (new SerialNumberFormatter())->setModel(new Invoice())->setCompany(1);
        $this->assertSame('BOS-000325', $f->setCustomer($bos)->getNextNumber());
        $f2 = (new SerialNumberFormatter())->setModel(new Invoice())->setCompany(1);
        $this->assertSame('INV-000325', $f2->setCustomer($inv)->getNextNumber());
    }

    public function test_bos_falls_back_to_invoice_format_when_bos_format_missing(): void
    {
        CompanySetting::setSettings(['invoice_number_format' => '{{SERIES:INV}}{{DELIMITER:-}}{{SEQUENCE:3}}'], 1);
        $bos = $this->row('customers', ['company_id' => 1, 'name' => 'B', 'document_type' => 'BILL_OF_SUPPLY']);
        $this->assertSame('INV-001', (new SerialNumberFormatter())->setModel(new Invoice())->setCompany(1)->setCustomer($bos)->getNextNumber());
    }

    public function test_customer_series_and_sequence_placeholders(): void
    {
        CompanySetting::setSettings(['invoice_number_format' => '{{CUSTOMER_SERIES}}{{CUSTOMER_SEQUENCE:4}}'], 1);
        $c = $this->row('customers', ['company_id' => 1, 'name' => 'C', 'prefix' => 'ACM']);
        $this->seedInvoice(1, 1, $c, 6);
        $f = (new SerialNumberFormatter())->setModel(new Invoice())->setCompany(1)->setCustomer($c);
        $this->assertSame('ACM0007', $f->getNextNumber());
    }

    public function test_random_sequence_is_hex_of_requested_length(): void
    {
        CompanySetting::setSettings(['invoice_number_format' => '{{RANDOM_SEQUENCE:8}}'], 1);
        $n = (new SerialNumberFormatter())->setModel(new Invoice())->setCompany(1)->getNextNumber();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $n);
    }

    public function test_existing_document_keeps_its_sequence_number(): void
    {
        CompanySetting::setSettings(['invoice_number_format' => '{{SEQUENCE:4}}'], 1);
        $this->seedInvoice(1, 7);
        $id = \DB::table('invoices')->value('id');
        $this->seedInvoice(1, 8);
        $n = (new SerialNumberFormatter())->setModel(new Invoice())->setCompany(1)->setModelObject($id)->getNextNumber();
        $this->assertSame('0007', $n, 'editing must not renumber');
    }

    // ---- PurchaseNumbers -------------------------------------------------------
    public function test_purchase_numbers_default_formats_and_collision_suffix(): void
    {
        [$n, $s] = PurchaseNumbers::next('bill', 1);
        $this->assertSame('BILL-000001/'.date('m').'/'.date('Y'), $n);
        $this->assertSame(1, $s);
        $this->row('bills', ['company_id' => 1, 'sequence_number' => 4, 'bill_number' => 'BILL-000005/'.date('m').'/'.date('Y')]);
        [$n2, $s2] = PurchaseNumbers::next('bill', 1);
        $this->assertSame(5, $s2);
        $this->assertSame('BILL-000005/'.date('m').'/'.date('Y').'-1', $n2, 'collides with manual number -> suffix');
        [$n3] = PurchaseNumbers::next('vendor_estimate', 1);
        $this->assertSame('VEST-000001', $n3);
        [$n4] = PurchaseNumbers::next('bill_payment', 2);
        $this->assertSame('PAYOUT-000001', $n4);
    }

    public function test_credit_and_debit_notes_share_one_sequence(): void
    {
        $this->row('sales_notes', ['company_id' => 1, 'sequence_number' => 2, 'note_number' => 'CN-000002', 'note_type' => 'CREDIT']);
        [$n, $s] = PurchaseNumbers::next('debit_note', 1);
        $this->assertSame(3, $s);
        $this->assertStringStartsWith('DN-000003/', $n);
    }

    // ---- BillCalculator --------------------------------------------------------
    public function test_bill_calculator_item_discount_and_bill_level_tax(): void
    {
        $this->row('tax_types', ['company_id' => 1, 'name' => 'GST18', 'percent' => 18]);
        $r = BillCalculator::calculate(1, [
            'tax_per_item' => 'NO',
            'items' => [
                ['name' => 'a', 'quantity' => 2, 'price' => 10000, 'discount_type' => 'percentage', 'discount' => 10],
                ['name' => 'b', 'quantity' => 1, 'price' => 5000, 'discount' => 99999], // fixed, capped at gross
            ],
            'discount_type' => 'fixed', 'discount' => 1000,
            'taxes' => [['name' => 'GST18', 'percent' => 18]],
        ]);
        $this->assertSame(18000, $r['items'][0]['total']);
        $this->assertSame(2000, $r['items'][0]['discount_val']);
        $this->assertSame(0, $r['items'][1]['total']);
        $this->assertSame(18000, $r['sub_total']);
        $this->assertSame(1000, $r['discount_val']);
        $this->assertSame(3060, $r['tax']); // 17000 * 18%
        $this->assertSame(18000 - 1000 + 3060, $r['total']);
        $this->assertSame(18.0, $r['taxes'][0]['percent']);
    }

    public function test_bill_calculator_per_item_tax_and_inference(): void
    {
        $r = BillCalculator::calculate(1, ['items' => [
            ['quantity' => 3, 'price' => 1000, 'taxes' => [['name' => 'VAT', 'percent' => 5]]],
        ]]);
        $this->assertSame('YES', $r['tax_per_item']);
        $this->assertSame(150, $r['tax']);
        $this->assertSame(3150, $r['total']);
        $this->assertSame([], $r['taxes'], 'no bill-level taxes when tax is per item');
    }

    public function test_bill_calculator_compound_tax_and_empty_payload(): void
    {
        $t = BillCalculator::taxes(1, [
            ['name' => 'Comp', 'percent' => 10, 'compound_tax' => 1],
            ['name' => 'Base', 'percent' => 10],
        ], 1000);
        $this->assertSame('Base', $t[0]['name']);
        $this->assertSame(100, $t[0]['amount']);
        $this->assertSame(110, $t[1]['amount']); // compound on 1000 + 100
        $this->assertSame(1, $t[1]['compound_tax']);

        $empty = BillCalculator::calculate(1, []);
        $this->assertSame(0, $empty['total']);
        $this->assertSame('NO', $empty['tax_per_item']);
    }

    public function test_bill_calculator_orders_compound_by_tax_config_not_only_request_flag(): void
    {
        $comp = $this->row('tax_types', ['company_id' => 1, 'name' => 'CfgComp', 'percent' => 10, 'compound_tax' => 1]);
        $base = $this->row('tax_types', ['company_id' => 1, 'name' => 'CfgBase', 'percent' => 10, 'compound_tax' => 0]);
        // request carries no compound flag; the tax type of the first row is configured compound
        $t = BillCalculator::taxes(1, [['tax_type_id' => $comp], ['tax_type_id' => $base]], 1000);
        $this->assertSame('CfgBase', $t[0]['name']);
        $this->assertSame(100, $t[0]['amount']);
        $this->assertSame('CfgComp', $t[1]['name']);
        $this->assertSame(1, $t[1]['compound_tax']);
        $this->assertSame(110, $t[1]['amount']);
    }

    public function test_bill_calculator_ignores_other_company_tax_type(): void
    {
        $other = $this->row('tax_types', ['company_id' => 2, 'name' => 'Secret', 'percent' => 40]);
        $t = BillCalculator::taxes(1, [['tax_type_id' => $other, 'percent' => 3, 'name' => 'Mine']], 1000);
        $this->assertNull($t[0]['tax_type_id']);
        $this->assertSame(3.0, $t[0]['percent']);
        $this->assertSame(30, $t[0]['amount']);
    }

    // ---- TaxDeductionService ---------------------------------------------------
    public function test_tds_seed_is_idempotent(): void
    {
        $s = new TaxDeductionService();
        $first = $s->seedCompany(1);
        $this->assertSame(count(config('tax_india.tds')), $first['tds']);
        $this->assertSame(count(config('tax_india.tcs')), $first['tcs']);
        $this->assertSame(['tds' => 0, 'tcs' => 0], $s->seedCompany(1));
        $this->assertSame(['tds' => count(config('tax_india.tds')), 'tcs' => count(config('tax_india.tcs'))], $s->seedCompany(2));
    }

    public function test_tds_compute_threshold_and_cumulative_rules(): void
    {
        $s = new TaxDeductionService();
        $s->seedCompany(1);
        $on = config('tax_india.effective_from');
        $L = 100; // rupee -> paise
        // 194J-B: 10%, annual 50,000
        $r = $s->compute('tds', 1, '194J-B', 20000 * $L, false, true, $on);
        $this->assertSame('below_threshold', $r['reason']);
        $this->assertSame(0, $r['tax']);
        // crossing threshold -> tax on cumulative (45k ytd + 20k)
        $r = $s->compute('tds', 1, '194J-B', 20000 * $L, false, true, $on, 45000 * $L);
        $this->assertSame('ok', $r['reason']);
        $this->assertSame(65000 * $L, $r['base']);
        $this->assertSame(6500 * $L, $r['tax']);
        // already over threshold: tax only on this payment
        $r = $s->compute('tds', 1, '194J-B', 10000 * $L, false, true, $on, 60000 * $L);
        $this->assertSame(1000 * $L, $r['tax']);
        // no PAN -> max(rate, 20%)
        $r = $s->compute('tds', 1, '194J-B', 60000 * $L, false, false, $on);
        $this->assertSame(2000, $r['rate_bp']);
        $this->assertSame(12000 * $L, $r['tax']);
    }

    public function test_tds_single_threshold_and_unknown_section_and_bad_kind(): void
    {
        $s = new TaxDeductionService();
        $s->seedCompany(1);
        $on = config('tax_india.effective_from');
        // 194C: single 30k, annual 100k. A 30k payment trips the single limit even when cumulative is low.
        $r = $s->compute('tds', 1, '194C', 30000 * 100, false, true, $on);
        $this->assertSame('ok', $r['reason']);
        $this->assertSame(600 * 100, $r['tax']);
        // TCS vehicle: single-only threshold
        $this->assertSame('below_threshold', $s->compute('tcs', 1, '206C-VEHICLE', 500000 * 100, true, true, $on)['reason']);
        $this->assertSame('section_not_found', $s->compute('tds', 1, 'NOPE', 1, true, true, $on)['reason']);
        $this->assertSame('section_not_found', $s->compute('tds', 2, '194C', 1, true, true, $on)['reason'], 'tenant isolation');
        $this->assertSame('section_not_found', $s->compute('tds', 1, '194C', 1, true, true, '1990-01-01')['reason'], 'before effective_from');
        $this->expectException(\InvalidArgumentException::class);
        $s->compute('gst', 1, 'x', 1, true, true, $on);
    }
}
