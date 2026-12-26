<?php

namespace Tests\Unit\GstCompliance;

use Crater\Models\CompanySetting;
use Crater\Support\Gst\HsnDigits;
use Illuminate\Support\Facades\DB;
use Modules\GstCompliance\Export\GstrJsonExporter;

/**
 * G4 (CDNR / CDNUR in the GSTR-1 export JSON + validation list) and G5 (HSN minimum digits by turnover as a warning).
 */
class NotesAndHsnExportTest extends GstComplianceTestCase
{
    /** @var GstrJsonExporter */
    private $x;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildNoteSchema();
        $this->seedComplianceScenario();
        $this->x = app(GstrJsonExporter::class);
    }

    private function seedNotes(): void
    {
        $this->note(1, 'CN-000001/12/2026', '2026-12-15', 1, 1, 'CREDIT', [['Consulting', 1, 20000, '998311']], [['CGST 9%', 9, 1800], ['SGST 9%', 9, 1800]], 0, ['recipient_gstin' => $this->g['intra']]);
        $this->note(2, 'CN-000003/12/2026', '2026-12-17', 4, 4, 'CREDIT', [['Equipment', 1, 5000000, '8471', [['IGST 18%', 18, 900000]]]]);
        $this->note(3, 'CN-000004/12/2026', '2026-12-18', 3, 3, 'CREDIT', [['Service', 1, 10000, '998311', [['IGST 18%', 18, 1800]]]]);
    }

    public function test_export_json_contains_cdnr_and_cdnur_and_validates_clean(): void
    {
        $this->seedNotes();
        $out = $this->x->gstr1(1, '2026-12-01', '2026-12-31');

        $this->assertCount(1, $out['json']['cdnr']);
        $this->assertSame('C', $out['json']['cdnr'][0]['nt'][0]['ntty']);
        $this->assertCount(1, $out['json']['cdnur']);
        $this->assertSame('B2CL', $out['json']['cdnur'][0]['typ']);

        $codes = array_column($out['issues'], 'code');
        foreach (['invalid_note_type', 'invalid_note_number', 'missing_original_invoice', 'invalid_cdnur_type', 'invalid_amount', 'invalid_rate', 'invalid_pos', 'invalid_pre_gst_flag'] as $bad) {
            $this->assertNotContains($bad, $codes, json_encode($out['issues']));
        }
        // the B2CS credit note was netted: a negative-free but reduced row, and negatives are legitimate in table 7
        $this->assertSame([], array_filter($out['issues'], function ($i) {
            return strpos($i['path'], 'b2cs') === 0;
        }));
    }

    public function test_validator_flags_broken_notes_with_json_paths(): void
    {
        $bad = ['gstin' => $this->gstin('33', 'AAACT1234F'), 'fp' => '122026', 'hash' => 'x',
            'cdnr' => [['ctin' => 'bad', 'nt' => [['ntty' => 'X', 'nt_num' => 'TOO-LONG-NOTE-NUMBER-1', 'nt_dt' => '2026-12-01', 'val' => -1, 'pos' => '00', 'p_gst' => 'maybe', 'inum' => '', 'idt' => '', 'itms' => []]]]],
            'cdnur' => [['typ' => 'NOPE', 'ntty' => 'C', 'nt_num' => 'OK', 'nt_dt' => '01-12-2026', 'val' => 1, 'p_gst' => 'N', 'inum' => 'I1', 'idt' => '01-12-2026', 'itms' => [['itm_det' => ['rt' => 17, 'txval' => 1, 'iamt' => 0, 'csamt' => 0]]]]]];
        $paths = [];
        foreach ($this->x->validateGstr1($bad) as $i) {
            $paths[$i['path']] = $i['code'];
        }

        $this->assertSame('invalid_gstin', $paths['cdnr[0].ctin']);
        $this->assertSame('invalid_note_type', $paths['cdnr[0].nt[0].ntty']);
        $this->assertSame('invalid_note_number', $paths['cdnr[0].nt[0].nt_num']);
        $this->assertSame('invalid_date_format', $paths['cdnr[0].nt[0].nt_dt']);
        $this->assertSame('invalid_pre_gst_flag', $paths['cdnr[0].nt[0].p_gst']);
        $this->assertSame('missing_original_invoice', $paths['cdnr[0].nt[0].inum']);
        $this->assertSame('invalid_amount', $paths['cdnr[0].nt[0].val']);
        $this->assertSame('invalid_pos', $paths['cdnr[0].nt[0].pos']);
        $this->assertSame('no_items', $paths['cdnr[0].nt[0].itms']);
        $this->assertSame('invalid_cdnur_type', $paths['cdnur[0].typ']);
        $this->assertSame('invalid_rate', $paths['cdnur[0].itms[0].itm_det.rt']);
    }

    // ------------------------------------------------------------------ G5

    public function test_hsn_digits_by_turnover_band(): void
    {
        $this->assertSame(4, HsnDigits::required(1), 'turnover unknown -> 4 digits');
        CompanySetting::setSettings(['gst_aggregate_turnover' => (string) 5000000000], 1); // exactly INR 5 crore
        $this->assertSame(4, HsnDigits::required(1), 'up to 5 crore -> 4');
        CompanySetting::setSettings(['gst_aggregate_turnover' => (string) 5000000001], 1);
        $this->assertSame(6, HsnDigits::required(1), 'above 5 crore -> 6');

        $this->assertNull(HsnDigits::warning('', 1), 'missing HSN is another warning');
        $this->assertNull(HsnDigits::warning('998311', 1));
        $w = HsnDigits::warning('8471', 1);
        $this->assertSame(['hsn_below_min_digits', 'gst.hsn_min_digits', ['digits' => 6, 'have' => 4]], [$w['code'], $w['message_key'], $w['params']]);
    }

    public function test_gstr1_export_warns_about_short_hsn_above_five_crore_and_never_blocks(): void
    {
        $small = $this->x->gstr1(1, '2026-12-01', '2026-12-31');
        $this->assertNotContains('hsn_below_min_digits', array_column($small['issues'], 'code'), 'the scenario uses 4+ digit codes: fine under 5 crore');

        CompanySetting::setSettings(['gst_aggregate_turnover' => (string) 9000000000], 1);
        $big = $this->x->gstr1(1, '2026-12-01', '2026-12-31');
        $warn = array_values(array_filter($big['issues'], function ($i) {
            return $i['code'] === 'hsn_below_min_digits';
        }));

        $this->assertNotEmpty($warn);
        $this->assertSame('warning', $warn[0]['severity']);
        $this->assertSame(6, $warn[0]['params']['digits']);
        $this->assertSame('gst.hsn_min_digits', $warn[0]['message_key']);
        $this->assertNotEmpty($big['json']['hsn']['data'], 'the file is still produced');
        // 998311 (6 digits) is fine, 8471 / 4901 / 1001 / 1002 / 9999 (4 digits) are not
        $paths = array_column($warn, 'path');
        $codes = array_column($big['json']['hsn']['data'], 'hsn_sc');
        foreach ($codes as $i => $hsn) {
            $this->assertSame(strlen($hsn) < 6, in_array("hsn.data[$i].hsn_sc", $paths, true), $hsn);
        }
    }

    public function test_free_report_carries_the_same_hsn_warning(): void
    {
        CompanySetting::setSettings(['gst_aggregate_turnover' => (string) 9000000000], 1);
        $r = (new \Crater\Services\Gst\Gstr1Service(\Crater\Services\Gst\GstContext::for(1)))->build('2026-12-01', '2026-12-31');
        $w = array_values(array_filter($r['warnings'], function ($x) {
            return $x['code'] === 'hsn_below_min_digits';
        }));
        $this->assertNotEmpty($w);
        $this->assertSame(6, $w[0]['digits']);
        $this->assertSame(0, DB::table('items')->count(), 'nothing else touched');
    }
}
