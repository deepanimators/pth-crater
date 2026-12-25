<?php

namespace Tests\Unit\GstCompliance;

use Crater\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Modules\GstCompliance\Export\GstrJsonExporter;
use Modules\GstCompliance\Gstr2b\Gstr2bService;
use Modules\GstCompliance\Providers\GstComplianceServiceProvider;

class ExportAndWiringTest extends GstComplianceTestCase
{
    /** @var GstrJsonExporter */
    private $x;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedComplianceScenario();
        $this->x = app(GstrJsonExporter::class);
    }

    // ------------------------------------------------------------------ GSTR-1 / 3B export

    public function test_gstr1_export_is_the_free_report_plus_a_validation_list()
    {
        $out = $this->x->gstr1(1, '2026-12-01', '2026-12-31');

        $this->assertSame('GSTR1_'.$this->gstin('33', 'AAACT1234F').'_122026.json', $out['filename']);
        $this->assertSame('122026', $out['json']['fp']);
        $this->assertSame($this->gstin('33', 'AAACT1234F'), $out['json']['gstin']);
        $this->assertEqualsCanonicalizing([$this->g['inter'], $this->g['intra']], array_column($out['json']['b2b'], 'ctin'));
        $this->assertSame('INV-000001/12/26', $out['json']['b2b'][array_search($this->g['intra'], array_column($out['json']['b2b'], 'ctin'))]['inv'][0]['inum']);

        $codes = array_column($out['issues'], 'code');
        $this->assertContains('placeholder_hash', $codes, 'the file never pretends to carry a real checksum');
        $this->assertContains('invoice_number_shortened_for_portal', $codes);
        $this->assertNotContains('invalid_gstin', $codes);
        $this->assertNotContains('invalid_amount', $codes);
        $this->assertNotContains('invalid_rate', $codes);
        $this->assertNotContains('invalid_date_format', $codes);
    }

    public function test_validator_catches_structural_problems_with_json_paths()
    {
        $bad = [
            'gstin' => '33AAACT1234F1ZZ', 'fp' => '132026', 'hash' => 'hash',
            'b2b' => [['ctin' => 'short', 'inv' => [['inum' => 'THIS-INVOICE-NUMBER-IS-FAR-TOO-LONG', 'idt' => '2026-12-05', 'val' => -1, 'pos' => '99X', 'rchrg' => 'maybe',
                'itms' => [['num' => 1, 'itm_det' => ['txval' => 100.005, 'rt' => 17, 'iamt' => 0, 'camt' => 9, 'samt' => 9, 'csamt' => 0]]]], ['inum' => 'OK', 'idt' => '05-12-2026', 'val' => 1, 'itms' => []]]]],
            'b2cs' => [['pos' => '00', 'rt' => 18, 'txval' => 1, 'iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0]],
            'hsn' => ['data' => [['hsn_sc' => '12', 'uqc' => '']]],
        ];
        $paths = [];
        foreach ($this->x->validateGstr1($bad) as $i) {
            $paths[$i['path']] = $i['code'];
        }

        $this->assertSame('invalid_gstin', $paths['gstin']);
        $this->assertSame('invalid_filing_period', $paths['fp']);
        $this->assertSame('invalid_gstin', $paths['b2b[0].ctin']);
        $this->assertSame('invalid_invoice_number', $paths['b2b[0].inv[0].inum']);
        $this->assertSame('invalid_date_format', $paths['b2b[0].inv[0].idt']);
        $this->assertSame('invalid_amount', $paths['b2b[0].inv[0].val']);
        $this->assertSame('invalid_reverse_charge', $paths['b2b[0].inv[0].rchrg']);
        $this->assertSame('invalid_rate', $paths['b2b[0].inv[0].itms[0].itm_det.rt']);
        $this->assertSame('invalid_amount', $paths['b2b[0].inv[0].itms[0].itm_det.txval'], 'more than 2 decimals');
        $this->assertSame('no_items', $paths['b2b[0].inv[1].itms']);
        $this->assertSame('invalid_pos', $paths['b2cs[0].pos']);
        $this->assertSame('invalid_hsn', $paths['hsn.data[0].hsn_sc']);
        $this->assertSame('missing_uqc', $paths['hsn.data[0].uqc']);
    }

    public function test_gstr3b_export_is_complete_and_defaults_itc_to_the_books()
    {
        $out = $this->x->gstr3b(1, '2026-12-01', '2026-12-31');

        $this->assertSame('books', $out['itc_source']);
        $this->assertSame('122026', $out['json']['ret_period']);
        $this->assertArrayHasKey('inward_sup', $out['json']);
        $this->assertSame([], $out['issues'], json_encode($out['issues']));
        $this->assertSame(['OTH', 0.0], [$out['json']['itc_elg']['itc_avl'][4]['ty'], (float) $out['json']['itc_elg']['itc_avl'][4]['camt']]);
    }

    public function test_gstr3b_can_take_itc_from_the_gstr2b_reconciliation()
    {
        $own = $this->gstin('33', 'AAACT1234F');
        $s1 = $this->gstin('33', 'AABCS1111A');
        $this->vendor(1, 'Sigma Supplies', $s1);
        $this->bill(1, 1, 'A/001', '2026-12-02', 100000, ['CGST 9%' => 9000, 'SGST 9%' => 9000]);
        $this->bill(2, 1, 'A/005', '2026-12-05', 500000, ['CGST 9%' => 40000, 'SGST 9%' => 40000], false);
        $doc = json_decode(str_replace(['@OWN@', '@S1@', '@S2@'], [$own, $s1, $this->gstin('27', 'AABCS2222B')], file_get_contents(__DIR__.'/fixtures/gstr2b_122026.json')), true);
        app(Gstr2bService::class)->import(1, $doc);

        $out = $this->x->gstr3b(1, '2026-12-01', '2026-12-31', null, true);
        $this->assertSame('gstr2b', $out['itc_source']);
        $oth = $out['json']['itc_elg']['itc_avl'][4];
        $this->assertSame(['OTH', 90.0, 90.0], [$oth['ty'], $oth['camt'], $oth['samt']], 'A/001 eligible; A/005 blocked in books');
        $this->assertSame(['iamt' => 0.0, 'camt' => 90.0, 'samt' => 90.0, 'csamt' => 0.0], $out['json']['itc_elg']['itc_net']);

        // no 2B imported for another period: falls back to the books instead of reporting zero ITC
        $other = $this->x->gstr3b(1, '2027-01-01', '2027-01-31', null, true);
        $this->assertSame('books', $other['itc_source']);
    }

    public function test_exports_are_audited()
    {
        $this->x->gstr1(1, '2026-12-01', '2026-12-31');
        $this->x->gstr3b(1, '2026-12-01', '2026-12-31');
        $this->assertSame(['exported', 'exported'], array_column($this->audit, 'event'));
        $this->assertSame(['GSTR-1 122026', 'GSTR-3B 122026'], array_column($this->audit, 'label'));
    }

    public function test_existing_free_reports_are_untouched_by_the_module()
    {
        $routes = collect(Route::getRoutes()->getRoutes())->filter(function ($r) {
            return strpos($r->uri(), 'api/v1/gst/reports/') === 0;
        });
        $this->assertGreaterThan(0, $routes->count());
        foreach ($routes as $r) {
            $this->assertNotContains('module:gst-compliance', $r->gatherMiddleware());
        }
    }

    // ------------------------------------------------------------------ wiring

    public function test_every_module_route_sits_behind_the_licence_gate_and_owner_auth()
    {
        $routes = collect(Route::getRoutes()->getRoutes())->filter(function ($r) {
            return strpos($r->uri(), 'api/v1/gst-compliance') === 0;
        });

        $this->assertGreaterThanOrEqual(25, $routes->count());
        foreach ($routes as $r) {
            $mw = $r->gatherMiddleware();
            $this->assertContains('module:gst-compliance', $mw, $r->uri());
            $this->assertNotEmpty(array_filter($mw, function ($m) {
                return is_string($m) && strpos($m, 'auth') !== false;
            }), 'authenticated: '.$r->uri());
        }
    }

    public function test_manifest_is_discovered_and_does_not_disturb_other_modules()
    {
        $registry = new ModuleRegistry();
        $this->assertEmpty($registry->errors());
        $m = $registry->get('gst-compliance');

        $this->assertSame([GstComplianceServiceProvider::class], $m['providers']);
        $this->assertSame([], $m['depends_on'], 'a licence for accounting must not be required, and accounting dependents stay unchanged');
        $this->assertNotContains('gst-compliance', $registry->dependentsOf('accounting'), 'gst-compliance must not hang off accounting');
        $this->assertEmpty(array_diff(['banking', 'purchases'], $registry->dependentsOf('accounting')), 'existing accounting dependents stay unchanged');
        $this->assertTrue(is_dir($m['path'].'/Database/Migrations'));
        $this->assertSame(['gst_gsp_credentials', 'gst_outbox', 'gst_einvoices', 'gst_ewaybills', 'gst_gstr2b_imports', 'gst_gstr2b_entries', 'tds_challans', 'tds_deductions'], $m['migrations']['tables']);
    }

    public function test_migration_creates_all_tables_and_is_idempotent()
    {
        foreach ($this->tables() as $t) {
            $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable($t), $t);
        }
        (new \CreateGstComplianceTables())->up(); // second run is a no-op
        (new \CreateGstComplianceTables())->down();
        foreach ($this->tables() as $t) {
            $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable($t), $t);
        }
    }

    private function tables(): array
    {
        return ['gst_gsp_credentials', 'gst_outbox', 'gst_einvoices', 'gst_ewaybills', 'gst_gstr2b_imports', 'gst_gstr2b_entries', 'tds_challans', 'tds_deductions'];
    }

    public function test_secrets_never_appear_in_stored_rows_or_the_describe_view()
    {
        $this->enableGsp();
        $dump = json_encode(DB::table('gst_gsp_credentials')->get()).json_encode(app(\Modules\GstCompliance\Gsp\CredentialStore::class)->describe(1));
        foreach (['S3cret-pw', 'api-user', 'cs-123'] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
    }
}
