<?php

namespace Tests\Unit\GstCompliance;

use Illuminate\Support\Facades\DB;
use Modules\GstCompliance\Gstr2b\Gstr2bParser;
use Modules\GstCompliance\Gstr2b\Gstr2bService;

class Gstr2bTest extends GstComplianceTestCase
{
    private $own;
    private $s1;
    private $s2;
    /** @var Gstr2bService */
    private $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->own = $this->gstin('33', 'AAACT1234F');
        $this->s1 = $this->gstin('33', 'AABCS1111A');
        $this->s2 = $this->gstin('27', 'AABCS2222B');
        $this->svc = app(Gstr2bService::class);

        $this->vendor(1, 'Sigma Supplies', $this->s1);
        $this->vendor(2, 'Sigma Exports', $this->s2);
        $this->bill(1, 1, 'A/001', '2026-12-02', 100000, ['CGST 9%' => 9000, 'SGST 9%' => 9000]);                 // exact
        $this->bill(2, 1, 'A/002', '2026-12-03', 200000, ['CGST 9%' => 18050, 'SGST 9%' => 17950]);                // tolerance (50 each)
        $this->bill(3, 1, 'SI-0045', '2026-12-04', 50000, ['CGST 9%' => 4500, 'SGST 9%' => 4500]);                 // fuzzy number (SI-00045)
        $this->bill(4, 1, 'A/005', '2026-12-05', 500000, ['CGST 9%' => 40000, 'SGST 9%' => 40000]);                // mismatch (2B 45000 each)
        $this->bill(5, 1, 'A/006', '2026-12-06', 100000, ['CGST 9%' => 9000, 'SGST 9%' => 9000], false);          // exact, ITC blocked in books
        $this->bill(6, 2, 'X-9', '2026-12-07', 100000, ['IGST 18%' => 18000]);                                      // exact, 2B says ITC not available
        $this->bill(7, 2, 'X-11', '2026-12-08', 100000, ['IGST 18%' => 18000]);                                     // exact, reverse charge
        $this->bill(8, 2, 'X-77', '2026-12-10', 100000, ['IGST 18%' => 18000]);                                     // in books, not in 2B
        // another tenant's bills for the same supplier must never match company 1's entries
        $this->vendor(9, 'Sigma Supplies (other tenant)', $this->s1, 2);
        $this->bill(9, 9, 'A/001', '2026-12-02', 100000, ['CGST 9%' => 9000, 'SGST 9%' => 9000], true, 2);
    }

    private function doc(): array
    {
        $json = str_replace(['@OWN@', '@S1@', '@S2@'], [$this->own, $this->s1, $this->s2], file_get_contents(__DIR__.'/fixtures/gstr2b_122026.json'));

        return json_decode($json, true);
    }

    private function statuses(): array
    {
        return DB::table('gst_gstr2b_entries')->where('company_id', 1)->pluck('match_status', 'doc_no')->all();
    }

    // ------------------------------------------------------------------ parser

    public function test_parser_flattens_b2b_and_cdnr_into_minor_units_and_reports_skipped_sections()
    {
        $p = Gstr2bParser::parse($this->doc());

        $this->assertSame([$this->own, '122026'], [$p['gstin'], $p['period']]);
        $this->assertCount(9, $p['entries']);
        $this->assertSame(['isd', 'impg'], $p['skipped_sections']);

        $a1 = collect($p['entries'])->firstWhere('doc_no', 'A/001');
        $this->assertSame(['b2b', 'INV', '2026-12-02', 118000, 100000, 9000, 9000, 0], [$a1['section'], $a1['doc_type'], $a1['doc_date'], $a1['doc_value'], $a1['taxable'], $a1['cgst'], $a1['sgst'], $a1['igst']]);

        $x9 = collect($p['entries'])->firstWhere('doc_no', 'X-9'); // invoice-level amounts, no items[]
        $this->assertSame([100000, 18000, 'N', 'POS'], [$x9['taxable'], $x9['igst'], $x9['itc_avail'], $x9['itc_reason']]);
        $this->assertTrue(collect($p['entries'])->firstWhere('doc_no', 'X-11')['reverse_charge']);

        $cn = collect($p['entries'])->firstWhere('doc_no', 'CN-1');
        $this->assertSame(['cdnr', 'CRN'], [$cn['section'], $cn['doc_type']]);
    }

    public function test_parser_rejects_documents_that_are_not_gstr2b()
    {
        $this->expectException(\InvalidArgumentException::class);
        Gstr2bParser::parse(['data' => ['gstin' => $this->own]]);
    }

    // ------------------------------------------------------------------ import + reconcile

    public function test_reconciliation_levels()
    {
        $r = $this->svc->import(1, $this->doc());

        $this->assertSame(['exact' => 4, 'tolerance' => 1, 'fuzzy' => 1, 'mismatch' => 1, 'missing_in_books' => 2], $r['summary']);
        $s = $this->statuses();
        $this->assertSame('exact', $s['A/001']);
        $this->assertSame('tolerance', $s['A/002']);
        $this->assertSame('fuzzy', $s['SI-00045']);
        $this->assertSame('mismatch', $s['A/005']);
        $this->assertSame('exact', $s['A/006']);
        $this->assertSame('exact', $s['X-9']);
        $this->assertSame('missing_in_books', $s['X-10']);
        $this->assertSame('missing_in_books', $s['CN-1']);

        // matched to company 1's own bill, never the other tenant's identical A/001
        $this->assertSame(1, (int) DB::table('gst_gstr2b_entries')->where('doc_no', 'A/001')->value('bill_id'));
        $this->assertSame(['isd', 'impg'], $r['skipped_sections']);
        $this->assertSame(1, $r['books_not_in_2b']);
    }

    public function test_a_bill_is_used_for_one_entry_only()
    {
        // two identical 2B lines, one bill: one exact + one missing
        $doc = $this->doc();
        $dup = $doc['data']['docdata']['b2b'][0]['inv'][0];
        $dup['inum'] = 'A/001-COPY';
        $doc['data']['docdata']['b2b'][0]['inv'][] = $dup;
        $this->svc->import(1, $doc);

        $s = $this->statuses();
        $this->assertSame('exact', $s['A/001']);
        $this->assertNotSame('exact', $s['A/001-COPY'], 'the single bill cannot be claimed twice');
        $this->assertSame(1, DB::table('gst_gstr2b_entries')->where('bill_id', 1)->count());
    }

    public function test_diffs_and_itc_decisions_per_entry()
    {
        $this->svc->import(1, $this->doc());
        $rows = collect($this->svc->report(1, $this->own, '122026')['entries'])->keyBy('doc_no');

        $this->assertSame('eligible', $rows['A/001']['itc_decision']);
        $this->assertSame('eligible', $rows['A/002']['itc_decision']);
        $this->assertSame(['igst' => 0, 'cgst' => -50, 'sgst' => 50], array_intersect_key($rows['A/002']['diff'], array_flip(['igst', 'cgst', 'sgst'])), '2B minus books');
        $this->assertSame('hold', $rows['A/005']['itc_decision']);
        $this->assertSame(['taxable' => 0, 'igst' => 0, 'cgst' => 5000, 'sgst' => 5000, 'cess' => 0], $rows['A/005']['diff']);
        $this->assertSame('blocked_in_books', $rows['A/006']['itc_decision']);
        $this->assertSame('ineligible_2b', $rows['X-9']['itc_decision']);
        $this->assertSame('POS', $rows['X-9']['itc_note']);
        $this->assertSame('rcm', $rows['X-11']['itc_decision']);
        $this->assertSame('pending_booking', $rows['X-10']['itc_decision']);
        $this->assertSame('reversal', $rows['CN-1']['itc_decision']);

        // suggested IMS actions: accept clean matches, never auto-reject
        $this->assertSame('accepted', $rows['A/001']['suggested_action']);
        $this->assertSame('accepted', $rows['A/002']['suggested_action']);
        foreach (['SI-00045', 'A/005', 'X-10', 'CN-1'] as $no) {
            $this->assertSame('pending', $rows[$no]['suggested_action'], $no);
        }
        $this->assertNotContains('rejected', array_column($rows->all(), 'suggested_action'));
    }

    public function test_itc_totals_claim_the_lower_of_2b_and_books_and_report_reversals()
    {
        $this->svc->import(1, $this->doc());
        $r = $this->svc->report(1, $this->own, '122026');

        // A/001 9000 + A/002 18000 + SI 4500 + A/005 hold 40000 (lower of 45000/40000) = 71500; sgst takes the lower 17950 on A/002
        $this->assertSame(['igst' => 0, 'cgst' => 71500, 'sgst' => 71450, 'cess' => 0], $r['itc_claimable']);
        $this->assertSame(['igst' => 0, 'cgst' => 900, 'sgst' => 900, 'cess' => 0], $r['itc_reversal']);
        $this->assertEquals(['exact' => 4, 'tolerance' => 1, 'fuzzy' => 1, 'mismatch' => 1, 'missing_in_books' => 2], $r['counts']);
        $this->assertSame('X-77', $r['books_not_in_2b'][0]['doc_no']);
    }

    public function test_mismatch_report_and_csv_exclude_exact_matches_and_include_books_only_lines()
    {
        $this->svc->import(1, $this->doc());
        $m = $this->svc->mismatchReport(1, $this->own, '122026');

        $this->assertNotContains('exact', array_column($m['entries'], 'match_status'));
        $this->assertCount(5, $m['entries']);

        $csv = $this->svc->mismatchCsv($m);
        $lines = array_map('str_getcsv', array_filter(explode("\n", $csv)));
        $this->assertSame('side', $lines[0][0]);
        $this->assertCount(1 + 5 + 1, $lines);
        $this->assertSame('books', end($lines)[0]);
        $this->assertSame('X-77', end($lines)[4]);
        $a5 = collect($lines)->firstWhere(4, 'A/005');
        $this->assertSame('mismatch', $a5[11]);
        $this->assertSame('450.00', $a5[8], 'CSV amounts are rupees');
    }

    public function test_import_is_idempotent_and_batches_in_any_order_give_the_same_result()
    {
        $r1 = $this->svc->import(1, $this->doc());
        $r2 = $this->svc->import(1, $this->doc());
        $this->assertFalse($r1['duplicate']);
        $this->assertTrue($r2['duplicate']);
        $this->assertSame(9, DB::table('gst_gstr2b_entries')->count());

        // the 64 KB body limit: upload per supplier in separate partial documents
        DB::table('gst_gstr2b_entries')->delete();
        DB::table('gst_gstr2b_imports')->delete();
        $full = $this->doc();
        $partB = $partA = $full;
        $partA['data']['docdata'] = ['b2b' => [$full['data']['docdata']['b2b'][1]]];
        $partB['data']['docdata'] = ['b2b' => [$full['data']['docdata']['b2b'][0]], 'cdnr' => $full['data']['docdata']['cdnr']];
        $this->svc->import(1, $partA);
        $last = $this->svc->import(1, $partB);

        $this->assertSame(['exact' => 4, 'tolerance' => 1, 'fuzzy' => 1, 'mismatch' => 1, 'missing_in_books' => 2], $last['summary']);
        $this->assertSame(9, DB::table('gst_gstr2b_entries')->count());
    }

    public function test_reimport_keeps_the_users_ims_decision()
    {
        $this->svc->import(1, $this->doc());
        $id = (int) DB::table('gst_gstr2b_entries')->where('doc_no', 'A/005')->value('id');
        $this->svc->setImsAction(1, [$id], 'rejected');

        $changed = $this->doc();
        $changed['data']['docdata']['b2b'][0]['inv'][3]['items'][0]['txval'] = 5001.00;
        $this->svc->import(1, $changed);

        $e = DB::table('gst_gstr2b_entries')->where('id', $id)->first();
        $this->assertSame('rejected', $e->ims_action);
        $this->assertSame(500100, (int) $e->taxable);
    }

    // ------------------------------------------------------------------ IMS

    public function test_ims_actions_are_stored_queued_and_pushed_through_the_gsp()
    {
        $this->enableGsp();
        $this->svc->import(1, $this->doc());
        $ids = DB::table('gst_gstr2b_entries')->whereIn('doc_no', ['A/001', 'A/002'])->pluck('id')->map('intval')->all();

        $r = $this->svc->setImsAction(1, $ids, 'accepted');
        $this->assertSame(['updated' => 2, 'ignored' => []], $r);
        $this->assertSame(['accepted'], DB::table('gst_gstr2b_entries')->whereIn('id', $ids)->pluck('ims_action')->unique()->values()->all());
        $this->assertNull(DB::table('gst_gstr2b_entries')->whereIn('id', $ids)->value('ims_synced'), 'not on the portal yet');
        $this->assertSame(0, $this->gsp->callsTo('setImsActions'));

        $this->assertSame(1, $this->drain()['done']);
        $this->assertSame(['accepted', 'accepted'], array_column($this->gsp->imsReceived(), 'action'));
        $this->assertEqualsCanonicalizing([$this->s1, $this->s1], array_column($this->gsp->imsReceived(), 'ctin'));
        $this->assertSame('accepted', DB::table('gst_gstr2b_entries')->whereIn('id', $ids)->value('ims_synced'));

        // reject the mismatch, leave the rest pending
        $a5 = (int) DB::table('gst_gstr2b_entries')->where('doc_no', 'A/005')->value('id');
        $this->svc->setImsAction(1, [$a5], 'rejected');
        $this->drain();
        $this->assertSame('rejected', $this->gsp->imsReceived()[2]['action']);
        $this->assertSame('pending', DB::table('gst_gstr2b_entries')->where('doc_no', 'X-10')->value('ims_action'));
    }

    public function test_ims_rejects_unknown_actions_and_never_touches_other_tenants_entries()
    {
        $this->svc->import(1, $this->doc());
        $mine = (int) DB::table('gst_gstr2b_entries')->where('doc_no', 'A/001')->value('id');

        // company 2 has its own 2B entry
        $doc2 = $this->doc();
        $doc2['data']['gstin'] = DB::table('companies')->where('id', 2)->value('gstin');
        $this->svc->import(2, $doc2);
        $theirs = (int) DB::table('gst_gstr2b_entries')->where('company_id', 2)->where('doc_no', 'A/001')->value('id');

        $r = $this->svc->setImsAction(1, [$mine, $theirs], 'rejected');
        $this->assertSame(1, $r['updated']);
        $this->assertSame([$theirs], $r['ignored']);
        $this->assertSame('pending', DB::table('gst_gstr2b_entries')->where('id', $theirs)->value('ims_action'));

        $this->expectException(\InvalidArgumentException::class);
        $this->svc->setImsAction(1, [$mine], 'delete');
    }

    // ------------------------------------------------------------------ tenancy

    public function test_a_document_for_a_gstin_the_company_does_not_own_is_refused()
    {
        $doc = $this->doc();
        $doc['data']['gstin'] = DB::table('companies')->where('id', 2)->value('gstin'); // company 2's GSTIN pasted into company 1
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not a GSTIN of this company');
        $this->svc->import(1, $doc);
    }

    public function test_company_two_reconciles_only_against_its_own_books()
    {
        $this->bill(10, 9, 'A/002', '2026-12-03', 200000, ['CGST 9%' => 18000, 'SGST 9%' => 18000], true, 2);
        $doc = $this->doc();
        $doc['data']['gstin'] = DB::table('companies')->where('id', 2)->value('gstin');
        $r = $this->svc->import(2, $doc);

        $this->assertSame(2, $r['summary']['exact'], 'A/001 and A/002 exist in company 2 books only');
        $this->assertSame(0, DB::table('gst_gstr2b_entries')->where('company_id', 2)->whereIn('bill_id', [1, 2, 3, 4, 5, 6, 7, 8])->count());
        $this->assertSame(0, DB::table('gst_gstr2b_entries')->where('company_id', 1)->count());
        $this->assertSame([], $this->svc->report(1, $this->own, '122026')['entries']);
    }

    public function test_fetching_through_the_gsp_imports_the_same_document()
    {
        $this->enableGsp();
        $this->gsp->setGstr2b('122026', $this->doc());
        $r = $this->svc->fetch(1, $this->own, '122026');
        $this->assertSame(9, DB::table('gst_gstr2b_entries')->count());
        $this->assertSame(4, $r['summary']['exact']);
        $this->assertSame('gsp', DB::table('gst_gstr2b_imports')->value('source'));
    }

    public function test_import_is_audited_without_document_contents()
    {
        $this->svc->import(1, $this->doc());
        $this->assertCount(1, $this->audit);
        $a = $this->audit[0];
        $this->assertSame(['created', 1, 'GstGstr2b'], [$a['event'], $a['companyId'], $a['type']]);
        $this->assertSame(9, $a['new']['entries']);
        $this->assertStringNotContainsString('A/001', json_encode($a));
    }
}
