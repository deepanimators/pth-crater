<?php

namespace Tests\Unit\Gst;

use Crater\Services\Gst\GstContext;
use Crater\Services\Gst\Gstr1Service;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * G4: credit / debit notes in GSTR-1 (CDNR, CDNUR, netting into B2CS / nil). sqlite only.
 * Scenario invoices (BuildsGstFixtures::seedScenario): 1 intra B2B, 2 inter B2B, 3 inter B2CS, 4 inter B2CL (Delhi),
 * 5 export, 6 Bill of Supply to a registered buyer, 8 intra B2CS.
 */
class CreditDebitNotesGstr1Test extends TestCase
{
    use BuildsGstFixtures;

    private $g;
    private $built;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->buildSchema();
        $this->buildNoteSchema();
        $this->g = $this->seedScenario();
        request()->headers->set('company', '1');
    }

    private function seedNotes(): void
    {
        $intra = $this->g['intra'];
        // N1 credit note, intra registered: 200.00 back at 9% + 9% (note-level taxes)
        $this->note(1, 'CN-000001/12/2026', '2026-12-15', 1, 1, 'CREDIT', [['Consulting', 1, 20000, '998311']], [['CGST 9%', 9, 1800], ['SGST 9%', 9, 1800]], 0, ['recipient_gstin' => $intra, 'place_of_supply' => '33']);
        // N2 debit note, inter registered, item level IGST 18%
        $this->note(2, 'DN-000002/12/2026', '2026-12-16', 2, 2, 'DEBIT', [['Widget', 1, 10000, '8471', [['IGST 18%', 18, 1800]]]]);
        // N3 credit note against the B2CL invoice (inter-state, unregistered, Delhi)
        $this->note(3, 'CN-000003/12/2026', '2026-12-17', 4, 4, 'CREDIT', [['Equipment', 1, 5000000, '8471', [['IGST 18%', 18, 900000]]]]);
        // N4 credit note against the small inter-state B2C invoice -> netted in B2CS
        $this->note(4, 'CN-000004/12/2026', '2026-12-18', 3, 3, 'CREDIT', [['Service', 1, 10000, '998311', [['IGST 18%', 18, 1800]]]]);
        // N5 credit note against the export invoice (no tax)
        $this->note(5, 'CN-000005/12/2026', '2026-12-19', 5, 5, 'CREDIT', [['Software service', 1, 100000, '998314']]);
        // N6 credit note against the Bill of Supply issued to a registered buyer (no tax, registered -> CDNR with rate 0)
        $this->note(6, 'CN-000006/12/2026', '2026-12-20', 6, 6, 'CREDIT', [['Exempt service', 1, 5000, '9999']], [], 0, ['document_type' => 'BILL_OF_SUPPLY', 'recipient_gstin' => $intra]);
        // N7 debit note against the intra-state B2C invoice 8 -> netted in B2CS (intra)
        $this->note(7, 'DN-000007/12/2026', '2026-12-21', 7, 8, 'DEBIT', [['Item one', 1, 10000, '1001']], [['CGST 2.5%', 2.5, 250], ['SGST 2.5%', 2.5, 250]]);
        // N8 outside the period
        $this->note(8, 'CN-000008/01/2027', '2027-01-05', 1, 1, 'CREDIT', [['Consulting', 1, 1000, '998311']], [['CGST 9%', 9, 90], ['SGST 9%', 9, 90]], 0, ['recipient_gstin' => $intra]);
        // N9 credit note without any original invoice, unregistered, inter-state above the limit -> CDNUR B2CL by its own value
        $this->customer(9, 'Karnataka Bulk Buyer', ['state_code' => '29', 'gst_treatment' => 'UNREGISTERED']);
        $this->note(9, 'CN-000009/12/2026', '2026-12-22', 9, null, 'CREDIT', [['Bulk', 1, 12000000, '8471', [['IGST 18%', 18, 2160000]]]], [], 0, ['original_invoice_number' => 'OLD-1', 'original_invoice_date' => '2026-11-30']);
    }

    private function build(): array
    {
        return $this->built = (new Gstr1Service(GstContext::for(1)))->build('2026-12-01', '2026-12-31');
    }

    public function test_notes_do_not_appear_when_there_are_none_and_the_table_may_be_missing(): void
    {
        $r = $this->build();
        $this->assertSame([], $r['cdnr']);
        $this->assertSame([], $r['cdnur']);
        $this->assertNotContains('credit_debit_notes', $r['not_included']);

        Schema::drop('sales_note_taxes');
        Schema::drop('sales_note_items');
        Schema::drop('sales_notes');
        $this->assertSame([], $this->build()['cdnr'], 'code ships before the notes migration: no table, no notes');
    }

    public function test_cdnr_registered_notes_carry_note_type_original_invoice_and_the_value_tax_split(): void
    {
        $this->seedNotes();
        $r = $this->build();

        $this->assertEqualsCanonicalizing([$this->g['intra'], $this->g['inter']], array_keys($r['cdnr']));
        [$n1, $n6] = $r['cdnr'][$this->g['intra']];
        $this->assertSame(['C', 'CN-000001/12/2026', '2026-12-15', 23600, '33', 'INV-000001/12/2026', '2026-12-05'],
            [$n1['note_type'], $n1['number'], $n1['date'], $n1['total'], $n1['pos'], $n1['original_number'], $n1['original_date']]);
        $this->assertSame([20000, 1800, 1800, 0, 18.0], [$n1['lines'][0]['taxable'], $n1['lines'][0]['camt'], $n1['lines'][0]['samt'], $n1['lines'][0]['iamt'], $n1['lines'][0]['rate']]);
        $this->assertSame('CN-000006/12/2026', $n6['number']);
        $this->assertTrue($n6['lines'][0]['nil'], 'a Bill of Supply note carries no tax');

        $d = $r['cdnr'][$this->g['inter']][0];
        $this->assertSame(['D', 11800, 1800, 18.0], [$d['note_type'], $d['total'], $d['lines'][0]['iamt'], $d['lines'][0]['rate']]);
    }

    public function test_cdnur_only_for_b2cl_and_export_originals_or_an_unregistered_note_above_the_limit(): void
    {
        $this->seedNotes();
        $r = $this->build();

        $byNumber = [];
        foreach ($r['cdnur'] as $n) {
            $byNumber[$n['number']] = $n;
        }
        $this->assertEqualsCanonicalizing(['CN-000003/12/2026', 'CN-000005/12/2026', 'CN-000009/12/2026'], array_keys($byNumber));
        $this->assertSame(['B2CL', '07', 'INV-000004/12/2026'], [$byNumber['CN-000003/12/2026']['cdnur_type'], $byNumber['CN-000003/12/2026']['pos'], $byNumber['CN-000003/12/2026']['original_number']]);
        $this->assertSame('EXPWOP', $byNumber['CN-000005/12/2026']['cdnur_type']);
        $this->assertSame(['B2CL', 'OLD-1', '2026-11-30'], [$byNumber['CN-000009/12/2026']['cdnur_type'], $byNumber['CN-000009/12/2026']['original_number'], $byNumber['CN-000009/12/2026']['original_date']]);
        $this->assertEquals(['cdnr' => 3, 'cdnur' => 3, 'b2cs_adjusted' => 2, 'nil_adjusted' => 0, 'credit_notes' => 6, 'debit_notes' => 2],
            $r['note_totals']);
    }

    public function test_notes_against_b2cs_invoices_are_netted_in_b2cs_not_listed_in_cdnur(): void
    {
        $before = (new Gstr1Service(GstContext::for(1)))->build('2026-12-01', '2026-12-31');
        $this->seedNotes();
        $after = $this->build();

        $find = function (array $rows, string $sply, string $pos, float $rate) {
            foreach ($rows as $row) {
                if ($row['sply_ty'] === $sply && $row['pos'] === $pos && (float) $row['rate'] === $rate) {
                    return $row;
                }
            }

            return null;
        };

        // invoice 3 (inter, Karnataka, 18%): taxable 500.00, IGST 90.00; credit note N4 takes back 100.00 + 18.00
        $b = $find($before['b2cs'], 'INTER', '29', 18.0);
        $a = $find($after['b2cs'], 'INTER', '29', 18.0);
        $this->assertSame([50000, 9000], [$b['taxable'], $b['iamt']]);
        $this->assertSame([40000, 7200], [$a['taxable'], $a['iamt']]);

        // invoice 8 (intra, Tamil Nadu, 5% = 2.5 + 2.5): debit note N7 adds 100.00 + 2.50 + 2.50
        $b = $find($before['b2cs'], 'INTRA', '33', 5.0);
        $a = $find($after['b2cs'], 'INTRA', '33', 5.0);
        $this->assertSame([$b['taxable'] + 10000, $b['camt'] + 250, $b['samt'] + 250], [$a['taxable'], $a['camt'], $a['samt']]);
    }

    public function test_a_note_that_nets_to_zero_stays_visible_and_negative_taxable_is_allowed(): void
    {
        $this->note(1, 'CN-1', '2026-12-18', 3, 3, 'CREDIT', [['Service', 1, 50000, '998311', [['IGST 18%', 18, 9000]]]]);
        $r = $this->build();
        $row = array_values(array_filter($r['b2cs'], function ($x) {
            return $x['pos'] === '29';
        }))[0];
        $this->assertSame([0, 0], [$row['taxable'], $row['iamt']]);
    }

    public function test_note_totals_and_other_tables_are_not_disturbed(): void
    {
        $plain = (new Gstr1Service(GstContext::for(1)))->build('2026-12-01', '2026-12-31');
        $this->seedNotes();
        $r = $this->build();

        $this->assertSame($plain['totals'], $r['totals'], 'invoice totals are untouched');
        $this->assertSame($plain['b2b'], $r['b2b']);
        $this->assertSame($plain['b2cl'], $r['b2cl']);
        $this->assertSame($plain['exp'], $r['exp']);
    }

    public function test_portal_json_has_cdnr_and_cdnur_with_ntty_nt_num_nt_dt_p_gst_inum_idt(): void
    {
        $this->seedNotes();
        $svc = new Gstr1Service(GstContext::for(1));
        $json = $svc->toPortalJson($svc->build('2026-12-01', '2026-12-31'));

        $sup = null;
        foreach ($json['cdnr'] as $s) {
            if ($s['ctin'] === $this->g['intra']) {
                $sup = $s;
            }
        }
        $nt = $sup['nt'][0];
        $this->assertSame(['C', 'CN-000001/12/26', '15-12-2026', 236.0, '33', 'N', 'N', 'INV-000001/12/26', '05-12-2026'],
            [$nt['ntty'], $nt['nt_num'], $nt['nt_dt'], $nt['val'], $nt['pos'], $nt['rchrg'], $nt['p_gst'], $nt['inum'], $nt['idt']]);
        $this->assertEquals(['rt' => 18.0, 'txval' => 200.0, 'iamt' => 0.0, 'camt' => 18.0, 'samt' => 18.0, 'csamt' => 0.0], $nt['itms'][0]['itm_det']);

        $ur = [];
        foreach ($json['cdnur'] as $n) {
            $ur[$n['nt_num']] = $n;
        }
        $b2cl = $ur['CN-000003/12/26'];
        $this->assertSame(['B2CL', 'C', '07', 'INV-000004/12/26', '08-12-2026', 59000.0], [$b2cl['typ'], $b2cl['ntty'], $b2cl['pos'], $b2cl['inum'], $b2cl['idt'], $b2cl['val']]);
        $this->assertEquals(['rt' => 18.0, 'txval' => 50000.0, 'iamt' => 9000.0, 'csamt' => 0.0], $b2cl['itms'][0]['itm_det']);
        $this->assertSame('EXPWOP', $ur['CN-000005/12/26']['typ']);
        $this->assertArrayNotHasKey('pos', $ur['CN-000005/12/26']);
    }

    public function test_a_note_without_an_original_invoice_is_reported_with_a_warning(): void
    {
        $this->note(1, 'CN-1', '2026-12-18', 1, null, 'CREDIT', [['Consulting', 1, 10000, '998311']], [['CGST 9%', 9, 900], ['SGST 9%', 9, 900]], 0, ['recipient_gstin' => $this->g['intra']]);
        $r = $this->build();
        $codes = array_column(array_filter($r['warnings'], function ($w) {
            return $w['invoice'] === 'CN-1';
        }), 'code');
        $this->assertContains('note_without_original_invoice', $codes);
    }

    public function test_notes_of_other_companies_are_never_read(): void
    {
        DB::table('companies')->insert(['id' => 2, 'name' => 'Other', 'gstin' => $this->gstin('33', 'AAACO9999F'), 'state_code' => '33']);
        $this->note(1, 'CN-OTHER', '2026-12-18', 1, 1, 'CREDIT', [['X', 1, 100, '998311']], [], 0, ['company_id' => 2, 'recipient_gstin' => $this->g['intra']]);
        $this->assertSame([], $this->build()['cdnr']);
    }
}
