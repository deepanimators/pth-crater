<?php

namespace Tests\Unit\GstCompliance;

use Crater\Services\Tax\TaxDeductionService;
use Illuminate\Support\Facades\DB;
use Modules\GstCompliance\Tds\Form26Q;
use Modules\GstCompliance\Tds\TdsService;

class TdsTest extends GstComplianceTestCase
{
    /** @var TdsService */
    private $svc;
    /** @var Form26Q */
    private $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(TdsService::class);
        $this->f = app(Form26Q::class);
        app(TaxDeductionService::class)->seedCompany(1);
        app(TaxDeductionService::class)->seedCompany(2);
        DB::table('company_settings')->insert([
            ['option' => 'tds_tan', 'value' => 'CHET12345A', 'company_id' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['option' => 'tds_pan', 'value' => 'AAACT1234F', 'company_id' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('vendors')->insert(['id' => 1, 'company_id' => 1, 'name' => 'Priya Consulting', 'gstin' => null, 'pan' => 'ABCPK1234D']);
        DB::table('vendors')->insert(['id' => 2, 'company_id' => 1, 'name' => 'No PAN Traders', 'gstin' => null, 'pan' => null]);
        DB::table('vendors')->insert(['id' => 3, 'company_id' => 2, 'name' => 'Other Tenant Vendor', 'gstin' => null, 'pan' => 'AAAPL1234C']);
    }

    private function ded(array $over = []): object
    {
        return $this->svc->recordDeduction(1, array_merge(['section_code' => '194J-B', 'amount_paid' => 10000000, 'payment_date' => '2026-12-05', 'vendor_id' => 1, 'deductee_individual' => true], $over));
    }

    public function test_financial_year_quarter_and_deposit_due_dates()
    {
        $this->assertSame('2026-27', TdsService::fy('2026-04-01'));
        $this->assertSame('2025-26', TdsService::fy('2026-03-31'));
        $this->assertSame([1, 1, 2, 3, 3, 4, 4], array_map([TdsService::class, 'quarter'], ['2026-04-01', '2026-06-30', '2026-09-30', '2026-10-01', '2026-12-31', '2027-01-01', '2027-03-31']));

        $this->assertSame('2027-01-07', TdsService::depositDueDate('2026-12-05'));
        $this->assertSame('2026-12-07', TdsService::depositDueDate('2026-11-30'));
        $this->assertSame('2026-04-30', TdsService::depositDueDate('2026-03-15'), 'March deductions: 30 April');
    }

    public function test_deduction_uses_the_company_section_master_and_vendor_pan()
    {
        $d = $this->ded();

        $this->assertSame(1000000, (int) $d->tds_amount, '10% of Rs 100,000.00 = Rs 10,000.00');
        $this->assertSame(1000, (int) $d->rate_bp);
        $this->assertSame(['ABCPK1234D', 'Priya Consulting', '2026-27', 3], [$d->deductee_pan, $d->deductee_name, $d->fy, (int) $d->quarter]);
    }

    public function test_missing_pan_triggers_the_higher_rate()
    {
        $d = $this->ded(['vendor_id' => 2, 'deductee_individual' => false]);
        $this->assertSame(2000, (int) $d->rate_bp, '20% without PAN (s.206AA)');
        $this->assertSame(2000000, (int) $d->tds_amount);
        $this->assertNull($d->deductee_pan);
    }

    public function test_threshold_and_year_to_date_are_respected()
    {
        // 194J-B annual threshold Rs 50,000: the first Rs 30,000 payment is below it
        $a = $this->ded(['amount_paid' => 3000000]);
        $this->assertSame(0, (int) $a->tds_amount);
        // the payment that crosses the threshold carries tax on the cumulative amount (30,000 + 30,000)
        $b = $this->ded(['amount_paid' => 3000000, 'payment_date' => '2026-12-20']);
        $this->assertSame(600000, (int) $b->tds_amount);
    }

    public function test_deduction_validation_and_tenant_isolation()
    {
        foreach ([
            [['section_code' => '999Z'], 'not configured'],
            [['deductee_pan' => 'BAD'], 'PAN format'],
            [['vendor_id' => 3], 'Vendor not found'], // another company's vendor
            [['amount_paid' => -5], 'positive'],
            [['bill_id' => 99], 'Bill not found'],
        ] as [$over, $msg]) {
            try {
                $this->ded($over);
                $this->fail('expected failure: '.$msg);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($msg, $e->getMessage());
            }
        }
        $this->assertSame(0, DB::table('tds_deductions')->count());
    }

    public function test_one_deduction_per_bill_and_section()
    {
        DB::table('bills')->insert(['id' => 1, 'company_id' => 1, 'vendor_id' => 1, 'bill_number' => 'B1', 'bill_date' => '2026-12-01', 'status' => 'RECEIVED']);
        $this->ded(['bill_id' => 1, 'vendor_id' => null]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('already recorded');
        $this->ded(['bill_id' => 1, 'vendor_id' => null]);
    }

    public function test_challan_validation_totals_and_status()
    {
        foreach ([['bsr_code' => '12'], ['challan_serial' => '123456']] as $bad) {
            try {
                $this->svc->createChallan(1, array_merge(['section_code' => '194J-B', 'deposit_date' => '2026-12-30', 'tds_amount' => 1000000], $bad));
                $this->fail('expected failure');
            } catch (\InvalidArgumentException $e) {
                $this->assertTrue(true);
            }
        }

        $paid = $this->svc->createChallan(1, ['section_code' => '194J-B', 'deposit_date' => '2026-12-30', 'tds_amount' => 1000000, 'interest' => 5000, 'fee' => 1000, 'bsr_code' => '6390340', 'challan_serial' => '00112']);
        $this->assertSame([1006000, 'paid', '2026-27', 3], [(int) $paid->total, $paid->status, $paid->fy, (int) $paid->quarter]);

        $pending = $this->svc->createChallan(1, ['section_code' => '194J-B', 'deposit_date' => '2026-12-30', 'tds_amount' => 500]);
        $this->assertSame('pending', $pending->status);

        $this->assertTrue($this->svc->markVerified(1, (int) $paid->id));
        $this->assertFalse($this->svc->markVerified(1, (int) $pending->id), 'only a paid challan can be verified');
    }

    public function test_allocation_rules()
    {
        $d1 = $this->ded();
        $d2 = $this->ded(['payment_date' => '2026-12-10']);
        $other = $this->ded(['section_code' => '194H', 'amount_paid' => 10000000]);
        $challan = $this->svc->createChallan(1, ['section_code' => '194J-B', 'deposit_date' => '2027-01-05', 'tds_amount' => 1500000, 'bsr_code' => '6390340', 'challan_serial' => '00112']);

        try {
            $this->svc->allocate(1, (int) $challan->id, [$other->id]);
            $this->fail('different section');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('section', $e->getMessage());
        }
        try {
            $this->svc->allocate(1, (int) $challan->id, [$d1->id, $d2->id]);
            $this->fail('2 x 10,000 exceeds 15,000');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('exceeds', $e->getMessage());
        }

        $r = $this->svc->allocate(1, (int) $challan->id, [$d1->id]);
        $this->assertSame(['linked' => 1, 'allocated_tds' => 1000000, 'challan_tds' => 1500000, 'unallocated' => 500000], $r);
        $this->assertSame($challan->id, DB::table('tds_deductions')->where('id', $d1->id)->value('challan_id'));

        // another tenant's challan / deductions are invisible
        $theirs = $this->svc->createChallan(2, ['section_code' => '194J-B', 'deposit_date' => '2027-01-05', 'tds_amount' => 1000000]);
        try {
            $this->svc->allocate(1, (int) $theirs->id, [$d2->id]);
            $this->fail('other company challan');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Challan not found', $e->getMessage());
        }
        try {
            $this->svc->allocate(2, (int) $theirs->id, [$d2->id]);
            $this->fail('other company deduction');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('not found', $e->getMessage());
        }
    }

    public function test_challan_tracking_flags_undeposited_and_overdue_deductions()
    {
        $this->ded(); // deducted 5 Dec -> due 7 Jan
        $this->ded(['payment_date' => '2026-10-10']); // Q3, due 7 Nov
        $o = $this->svc->outstanding(1, '2026-27', 3, '2026-12-25');

        $this->assertCount(2, $o['undeposited_deductions']);
        $byDate = array_column($o['undeposited_deductions'], null, 'deduction_date');
        $this->assertTrue($byDate['2026-10-10']['overdue']);
        $this->assertSame('2026-11-07', $byDate['2026-10-10']['due_date']);
        $this->assertFalse($byDate['2026-12-05']['overdue']);

        $c = $this->svc->createChallan(1, ['section_code' => '194J-B', 'deposit_date' => '2027-01-05', 'tds_amount' => 2000000]); // not yet paid at the bank
        $o = $this->svc->outstanding(1, '2026-27', 3, '2026-12-25');
        $this->assertSame([['challan_id' => (int) $c->id, 'section_code' => '194J-B', 'status' => 'pending', 'tds_amount' => 2000000, 'allocated' => 0, 'unallocated' => 2000000]], $o['challans_to_review']);
        $this->assertSame([], $this->svc->outstanding(2, '2026-27', 3)['undeposited_deductions']);
    }

    public function test_form_26q_data_ties_deductions_to_challans_and_flags_gaps()
    {
        $d1 = $this->ded();
        $d2 = $this->ded(['vendor_id' => 2, 'deductee_individual' => false, 'payment_date' => '2026-12-12']);

        $r = $this->f->build(1, '2026-27', 3);
        $codes = array_column($r['issues'], 'code');
        $this->assertFalse($r['ready']);
        $this->assertSame(2, count(array_keys($codes, 'deduction_without_challan')));
        $this->assertSame(3000000, $r['totals']['tds_deducted']);
        $this->assertSame(3000000, $r['totals']['short_deposit']);

        $c1 = $this->svc->createChallan(1, ['section_code' => '194J-B', 'deposit_date' => '2027-01-05', 'tds_amount' => 3000000, 'bsr_code' => '6390340', 'challan_serial' => '00112']);
        $this->svc->allocate(1, (int) $c1->id, [$d1->id, $d2->id]);

        $r = $this->f->build(1, '2026-27', 3);
        $this->assertSame([], $r['issues']);
        $this->assertTrue($r['ready']);
        $this->assertSame(0, $r['totals']['short_deposit']);
        $this->assertSame('CHET12345A', $r['deductor']['tan']);
        $this->assertSame('2027-28', $r['deductor']['assessment_year']);

        $rows = array_column($r['deductees'], null, 'deduction_id');
        $this->assertSame(['02', 'ABCPK1234D'], [$rows[$d1->id]['deductee_code'], $rows[$d1->id]['pan']]);
        $this->assertSame('PANNOTAVBL', $rows[$d2->id]['pan']);
        $this->assertSame(['6390340', '00112', '2027-01-05'], [$rows[$d1->id]['bsr_code'], $rows[$d1->id]['challan_serial'], $rows[$d1->id]['deposit_date']]);
        $this->assertFalse($rows[$d1->id]['deposited_late'], 'deposited 5 Jan, due 7 Jan');
        $this->assertCount(1, $r['challans']);
        $this->assertSame(2, $r['challans'][0]['deductees']);
    }

    public function test_26q_reports_missing_deductor_identity_and_incomplete_challans()
    {
        DB::table('company_settings')->where('option', 'tds_tan')->update(['value' => 'BAD']);
        \Crater\Support\RequestMemo::forget('company_setting.1.tds_tan');
        $d = $this->ded();
        $c = $this->svc->createChallan(1, ['section_code' => '194J-B', 'deposit_date' => '2027-01-05', 'tds_amount' => 1000000]);
        $this->svc->allocate(1, (int) $c->id, [$d->id]);

        $codes = array_column($this->f->build(1, '2026-27', 3)['issues'], 'code');
        $this->assertContains('deductor_tan_invalid', $codes);
        $this->assertContains('challan_incomplete', $codes);

        // a late deposit is reported per deductee row (deposited 20 Jan, due 7 Jan)
        DB::table('tds_challans')->where('id', $c->id)->update(['deposit_date' => '2027-01-20', 'bsr_code' => '6390340', 'challan_serial' => '1']);
        $this->assertTrue($this->f->build(1, '2026-27', 3)['deductees'][0]['deposited_late']);
    }

    public function test_26q_csv_is_in_rupees_and_tenant_scoped()
    {
        $d = $this->ded();
        $this->svc->recordDeduction(2, ['section_code' => '194J-B', 'amount_paid' => 50000000, 'payment_date' => '2026-12-05', 'deductee_name' => 'Tenant Two Vendor', 'deductee_pan' => 'AAAPL1234C']);
        $c = $this->svc->createChallan(1, ['section_code' => '194J-B', 'deposit_date' => '2027-01-05', 'tds_amount' => 1000000, 'bsr_code' => '6390340', 'challan_serial' => '00112']);
        $this->svc->allocate(1, (int) $c->id, [$d->id]);

        $x = $this->f->export(1, '2026-27', 3);
        $this->assertCount(1, $x['deductees']);
        $lines = array_map('str_getcsv', array_filter(explode("\n", $x['csv']['deductees'])));
        $head = array_flip($lines[0]);
        $this->assertSame('100000.00', $lines[1][$head['amount_paid']]);
        $this->assertSame('10000.00', $lines[1][$head['tds_deducted']]);
        $this->assertStringNotContainsString('Tenant Two', $x['csv']['deductees']);
        $this->assertSame('10000.00', str_getcsv(explode("\n", $x['csv']['challans'])[1])[array_search('tds', str_getcsv(explode("\n", $x['csv']['challans'])[0]))]);
    }

    public function test_form_16a_data_per_deductee()
    {
        $d1 = $this->ded();
        $d2 = $this->ded(['payment_date' => '2026-12-20', 'amount_paid' => 2000000]);
        $this->ded(['vendor_id' => 2, 'deductee_individual' => false]);
        $c = $this->svc->createChallan(1, ['section_code' => '194J-B', 'deposit_date' => '2027-01-05', 'tds_amount' => 1000000, 'bsr_code' => '6390340', 'challan_serial' => '00112']);
        $this->svc->allocate(1, (int) $c->id, [$d1->id]);

        $a = $this->f->form16a(1, '2026-27', 3, 'abcpk1234d');
        $this->assertSame('Priya Consulting', $a['deductee']['name']);
        $this->assertCount(2, $a['rows']);
        $this->assertSame(1200000, $a['totals']['tds_deducted'], 'Rs 10,000 + Rs 2,000');
        $this->assertSame(1000000, $a['totals']['tds_deposited'], 'only the linked deduction counts as deposited');
        $this->assertSame('6390340', $a['challans'][0]['bsr_code']);
        $this->assertSame('CHET12345A', $a['deductor']['tan']);

        $this->assertCount(0, $this->f->form16a(2, '2026-27', 3, 'abcpk1234d')['rows'], 'company 2 has nothing for this PAN');
    }

    public function test_actions_are_audited()
    {
        $d = $this->ded();
        $c = $this->svc->createChallan(1, ['section_code' => '194J-B', 'deposit_date' => '2027-01-05', 'tds_amount' => 1000000, 'bsr_code' => '6390340', 'challan_serial' => '00112']);
        $this->svc->allocate(1, (int) $c->id, [$d->id]);
        $this->svc->markVerified(1, (int) $c->id);
        $this->f->export(1, '2026-27', 3);

        $this->assertSame(['TdsDeduction', 'TdsChallan', 'TdsChallan', 'TdsChallan', 'TdsReport'], array_column($this->audit, 'type'));
        $this->assertSame(['created', 'created', 'updated', 'status_changed', 'exported'], array_column($this->audit, 'event'));
    }
}
