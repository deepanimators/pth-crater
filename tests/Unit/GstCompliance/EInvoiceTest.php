<?php

namespace Tests\Unit\GstCompliance;

use Illuminate\Support\Facades\DB;
use Modules\GstCompliance\EInvoice\EInvoiceException;
use Modules\GstCompliance\EInvoice\EInvoicePayloadBuilder;
use Modules\GstCompliance\EInvoice\EInvoicePdf;
use Modules\GstCompliance\EInvoice\EInvoiceService;
use Modules\GstCompliance\Gsp\GspException;
use Modules\GstCompliance\Support\Jwt;

class EInvoiceTest extends GstComplianceTestCase
{
    /** @var EInvoiceService */
    private $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedComplianceScenario();
        $this->enableGsp();
        $this->svc = app(EInvoiceService::class);
        $this->svc->clock = function () {
            return $this->now;
        };
    }

    private function build(int $company, int $invoice): array
    {
        return app(EInvoicePayloadBuilder::class)->build($company, $invoice);
    }

    private function errorCodes(callable $fn): array
    {
        try {
            $fn();
        } catch (EInvoiceException $e) {
            return array_column($e->errors, 'code');
        }
        $this->fail('expected EInvoiceException');
    }

    // ------------------------------------------------------------------ payload

    public function test_intra_state_payload_matches_the_golden_inv_1_1_document()
    {
        $b = $this->build(1, 1);
        $golden = __DIR__.'/fixtures/einvoice_inv1_payload.json';

        if (getenv('UPDATE_GOLDEN')) {
            file_put_contents($golden, json_encode($b['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n");
        }
        $this->assertEquals(json_decode(file_get_contents($golden), true), json_decode(json_encode($b['payload']), true));
        $this->assertSame(['invoice_number_shortened_for_irp'], $b['warnings']);
    }

    public function test_mandatory_fields_formats_and_arithmetic_of_the_payload()
    {
        $p = $this->build(1, 1)['payload'];

        $this->assertSame('1.1', $p['Version']);
        $this->assertSame(['TaxSch' => 'GST', 'SupTyp' => 'B2B', 'RegRev' => 'N', 'IgstOnIntra' => 'N'], $p['TranDtls']);
        $this->assertSame('INV', $p['DocDtls']['Typ']);
        $this->assertMatchesRegularExpression('/^[A-Z1-9][A-Z0-9\/-]{0,15}$/', $p['DocDtls']['No']);
        $this->assertMatchesRegularExpression('/^\d{2}\/\d{2}\/\d{4}$/', $p['DocDtls']['Dt']);
        $this->assertMatchesRegularExpression('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $p['SellerDtls']['Gstin']);
        $this->assertSame('33', $p['SellerDtls']['Stcd']);
        $this->assertSame(600002, $p['SellerDtls']['Pin']);
        $this->assertSame('33', $p['BuyerDtls']['Pos']);
        $this->assertIsInt($p['BuyerDtls']['Pin']);

        $item = $p['ItemList'][0];
        $this->assertSame('998311', $item['HsnCd']);
        $this->assertSame('Y', $item['IsServc']);
        $this->assertSame(1000.0, $item['AssAmt']);
        $this->assertSame([18.0, 0.0, 90.0, 90.0], [$item['GstRt'], $item['IgstAmt'], $item['CgstAmt'], $item['SgstAmt']]);
        $this->assertEqualsWithDelta($item['AssAmt'] + $item['CgstAmt'] + $item['SgstAmt'], $item['TotItemVal'], 0.001);

        $v = $p['ValDtls'];
        $this->assertSame([1000.0, 90.0, 90.0, 0.0, 1180.0], [$v['AssVal'], $v['CgstVal'], $v['SgstVal'], $v['IgstVal'], $v['TotInvVal']]);
        $this->assertSame(0.0, $v['RndOffAmt']);
    }

    public function test_inter_state_invoice_splits_igst_per_item_and_keeps_totals_consistent()
    {
        $p = $this->build(1, 2)['payload'];

        $this->assertSame('27', $p['BuyerDtls']['Stcd']);
        $this->assertSame('27', $p['BuyerDtls']['Pos']);
        $this->assertCount(2, $p['ItemList']);
        $this->assertSame([18.0, 360.0, 0.0, 0.0], [$p['ItemList'][0]['GstRt'], $p['ItemList'][0]['IgstAmt'], $p['ItemList'][0]['CgstAmt'], $p['ItemList'][0]['SgstAmt']]);
        $this->assertSame([5.0, 50.0], [$p['ItemList'][1]['GstRt'], $p['ItemList'][1]['IgstAmt']]);
        $this->assertSame('N', $p['ItemList'][0]['IsServc']);
        $this->assertSame(3410.0, $p['ValDtls']['TotInvVal']);
        $this->assertSame(3000.0, $p['ValDtls']['AssVal']);
        $this->assertSame(410.0, $p['ValDtls']['IgstVal']);
        $this->assertEqualsWithDelta(array_sum(array_column($p['ItemList'], 'TotItemVal')), $p['ValDtls']['TotInvVal'], 0.01);
    }

    public function test_bill_of_supply_draft_and_non_b2b_documents_are_excluded()
    {
        $this->assertContains('bill_of_supply_excluded', $this->errorCodes(function () {
            $this->build(1, 6);
        }));
        $this->assertContains('invoice_is_draft', $this->errorCodes(function () {
            $this->build(1, 7);
        }));
        $this->assertContains('not_b2b', $this->errorCodes(function () { // B2C small
            $this->build(1, 3);
        }));
        $this->assertContains('not_b2b', $this->errorCodes(function () { // export
            $this->build(1, 5);
        }));
    }

    public function test_all_problems_are_reported_together_with_field_paths()
    {
        DB::table('customers')->where('id', 1)->update(['gstin' => '33AABCI1111A1Z0']); // bad check character
        DB::table('addresses')->where('customer_id', 1)->update(['zip' => '60A', 'city' => 'Ch']);
        DB::table('invoice_items')->where('invoice_id', 1)->update(['hsn_sac' => '12']);

        try {
            $this->build(1, 1);
            $this->fail('expected failure');
        } catch (EInvoiceException $e) {
            $codes = array_column($e->errors, 'code');
            foreach (['invalid_buyer_gstin', 'invalid_pincode', 'missing_location', 'invalid_hsn'] as $c) {
                $this->assertContains($c, $codes);
            }
            $fields = array_column($e->errors, 'field');
            $this->assertContains('BuyerDtls.Gstin', $fields);
            $this->assertContains('ItemList[1].HsnCd', $fields);
        }
    }

    public function test_sez_and_inconsistent_tax_split_are_rejected()
    {
        DB::table('customers')->where('id', 2)->update(['gst_treatment' => 'SEZ']);
        $this->assertContains('sez_not_supported', $this->errorCodes(function () {
            $this->build(1, 2);
        }));

        // IGST charged although supplier and place of supply are both Tamil Nadu
        DB::table('taxes')->where('invoice_id', 1)->delete();
        DB::table('taxes')->insert(['invoice_id' => 1, 'company_id' => 1, 'name' => 'IGST 18%', 'percent' => 18, 'amount' => 18000, 'base_amount' => 18000]);
        $codes = $this->errorCodes(function () {
            $this->build(1, 1);
        });
        $this->assertTrue(in_array('igst_on_intra_state', $codes, true) || in_array('tax_amount_mismatch', $codes, true) || in_array('total_mismatch', $codes, true), implode(',', $codes));
    }

    public function test_total_must_tie_to_the_lines_within_one_rupee()
    {
        DB::table('invoices')->where('id', 1)->update(['total' => 130000]);
        $this->assertContains('total_mismatch', $this->errorCodes(function () {
            $this->build(1, 1);
        }));

        DB::table('invoices')->where('id', 1)->update(['total' => 118050]); // 0.50 rupee rounding is accepted and reported as RndOffAmt
        $this->assertSame(0.5, $this->build(1, 1)['payload']['ValDtls']['RndOffAmt']);
    }

    public function test_foreign_company_invoice_is_not_found()
    {
        $this->assertContains('invoice_not_found', $this->errorCodes(function () {
            $this->build(2, 1);
        }));
    }

    // ------------------------------------------------------------------ life cycle

    public function test_request_then_outbox_generates_the_irn_and_stores_ack_and_signed_qr()
    {
        $row = $this->svc->request(1, 1);
        $this->assertSame('pending', $row->status);
        $this->assertSame(0, $this->gsp->callsTo('generateIrn'), 'no GSP call on the request thread');

        $r = $this->drain();
        $this->assertSame(1, $r['done']);

        $row = $this->svc->find(1, 1);
        $this->assertSame('generated', $row->status);
        $this->assertSame(64, strlen($row->irn));
        $this->assertMatchesRegularExpression('/^\d{12}$/', $row->ack_no);
        $this->assertNotEmpty($row->ack_date);
        $qr = Jwt::qrData($row->signed_qr);
        $this->assertSame($row->irn, $qr['Irn']);
        $this->assertSame('INV-000001/12/26', $qr['DocNo']);
        $this->assertSame(1180.0, (float) $qr['TotInvVal']);

        // idempotent: asking again changes nothing and calls nothing
        $again = $this->svc->request(1, 1);
        $this->assertSame($row->irn, $again->irn);
        $this->assertSame(1, $this->gsp->callsTo('generateIrn'));
    }

    public function test_signed_qr_can_be_verified_with_the_nic_public_key()
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privatePem);
        $publicPem = openssl_pkey_get_details($key)['key'];
        $this->gsp->signingKey = $privatePem;

        $this->svc->request(1, 1);
        $this->drain();
        $qrJwt = $this->svc->find(1, 1)->signed_qr;

        $this->assertTrue(Jwt::verify($qrJwt, $publicPem));
        $tampered = explode('.', $qrJwt);
        $tampered[1] = Jwt::b64(json_encode(['data' => json_encode(['Irn' => 'forged']), 'iss' => 'NIC']));
        $this->assertFalse(Jwt::verify(implode('.', $tampered), $publicPem));

        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertFalse(Jwt::verify($qrJwt, openssl_pkey_get_details($other)['key']));
    }

    public function test_irp_outage_retries_with_backoff_and_eventually_succeeds_without_duplicate_irn()
    {
        $this->svc->request(1, 1);
        $this->gsp->script('generateIrn', ...array_fill(0, 3, new GspException('transient', 'IRP down'))); // inline retries 1+2 = 3 attempts per run

        $r = $this->drain();
        $this->assertSame(['processed' => 1, 'done' => 0, 'retry' => 1, 'dead' => 0], array_intersect_key($r, array_flip(['processed', 'done', 'retry', 'dead'])));
        $job = DB::table('gst_outbox')->first();
        $this->assertSame('pending', $job->status);
        $this->assertSame($this->now + 60, (int) $job->next_attempt_at, 'first backoff step');
        $this->assertSame('pending', $this->svc->find(1, 1)->status);

        $this->assertSame(0, $this->drain()['processed'], 'not due yet');

        $this->now += 61;
        $this->assertSame(1, $this->drain()['done']);
        $this->assertSame('generated', $this->svc->find(1, 1)->status);
        $this->assertSame(1, DB::table('gst_outbox')->count());
    }

    public function test_lost_response_is_recovered_through_the_duplicate_error_without_a_second_irn()
    {
        $this->svc->request(1, 1);
        $this->drain();
        $irn = $this->svc->find(1, 1)->irn;

        // simulate: IRN exists at the IRP but our row is still pending (answer got lost) and the retry uses a NEW key
        DB::table('gst_einvoices')->where('invoice_id', 1)->update(['status' => 'pending', 'irn' => null, 'ack_no' => null, 'signed_qr' => null]);
        DB::table('gst_outbox')->delete();
        DB::table('invoice_items')->where('invoice_id', 1)->update(['name' => 'Consulting services']); // new payload hash -> new idempotency key
        $this->svc->request(1, 1);
        $this->drain();

        $row = $this->svc->find(1, 1);
        $this->assertSame('generated', $row->status);
        $this->assertSame($irn, $row->irn);
        $this->assertSame(1, $this->gsp->callsTo('getIrn'), 'recovered via getIrn after the duplicate answer');
    }

    public function test_irp_rejection_marks_the_invoice_failed_and_can_be_requested_again_after_a_fix()
    {
        $this->svc->request(1, 1);
        $this->gsp->script('generateIrn', new GspException('validation', 'Invalid HSN code', '2176'));

        $r = $this->drain();
        $this->assertSame(1, $r['dead']);
        $row = $this->svc->find(1, 1);
        $this->assertSame('failed', $row->status);
        $this->assertStringContainsString('Invalid HSN', $row->last_error);

        // fix the data (changes the payload hash -> new idempotency key) and request again
        DB::table('invoice_items')->where('invoice_id', 1)->update(['hsn_sac' => '998312']);
        $this->svc->request(1, 1);
        $this->assertSame(1, $this->drain()['done']);
        $this->assertSame('generated', $this->svc->find(1, 1)->status);
    }

    public function test_exhausted_retries_end_in_dead_and_failed_status()
    {
        $this->svc->request(1, 1);
        $this->gsp->script('generateIrn', ...array_fill(0, 40, new GspException('transient', 'down')));
        for ($i = 0; $i < 8; $i++) {
            $this->now += 90000;
            $this->drain();
        }
        $this->assertSame('dead', DB::table('gst_outbox')->value('status'));
        $this->assertSame('failed', $this->svc->find(1, 1)->status);
    }

    public function test_request_requires_enabled_einvoicing_for_the_gstin()
    {
        $this->enableGsp(1, null, false, true);
        $this->assertContains('einvoice_not_enabled', $this->errorCodes(function () {
            $this->svc->request(1, 1);
        }));
        $this->assertSame(0, DB::table('gst_outbox')->count());
        $this->assertNull($this->svc->find(1, 1));
    }

    public function test_cancel_within_the_window_with_reason_and_remark()
    {
        $this->svc->request(1, 1);
        $this->drain();

        $this->assertContains('invalid_reason', $this->errorCodes(function () {
            $this->svc->cancel(1, 1, '9', 'x');
        }));
        $this->assertContains('invalid_remark', $this->errorCodes(function () {
            $this->svc->cancel(1, 1, '2', '');
        }));
        $this->assertContains('not_cancellable', $this->errorCodes(function () {
            $this->svc->cancel(1, 3, '2', 'x');
        }));

        $this->now += 3600 * 5;
        $row = $this->svc->cancel(1, 1, '2', 'Wrong GSTIN keyed');
        $this->assertSame('cancel_pending', $row->status);
        $this->assertSame(1, $this->drain()['done']);

        $row = $this->svc->find(1, 1);
        $this->assertSame('cancelled', $row->status);
        $this->assertNotNull($row->cancelled_at);
        $this->assertSame('2', $row->cancel_reason_code);
        $this->assertSame('Wrong GSTIN keyed', $row->cancel_remark);

        // a cancelled IRN cannot be re-reported under the same invoice number
        $this->assertContains('irn_cancelled', $this->errorCodes(function () {
            $this->svc->request(1, 1);
        }));
    }

    public function test_cancel_after_the_window_is_refused_locally_and_the_gsp_is_never_called()
    {
        $this->svc->request(1, 1);
        $this->drain();
        $this->now += 24 * 3600 + 60;

        $this->assertContains('cancel_window_elapsed', $this->errorCodes(function () {
            $this->svc->cancel(1, 1, '2', 'late');
        }));
        $this->assertSame(0, $this->gsp->callsTo('cancelIrn'));
        $this->assertSame('generated', $this->svc->find(1, 1)->status);
    }

    public function test_cancel_rejected_by_the_irp_restores_the_generated_status()
    {
        $this->svc->request(1, 1);
        $this->drain();
        $this->svc->cancel(1, 1, '1', 'dup');
        $this->gsp->script('cancelIrn', new GspException('validation', 'IRN cannot be cancelled: e-way bill generated', '2142'));

        $this->assertSame(1, $this->drain()['dead']);
        $row = $this->svc->find(1, 1);
        $this->assertSame('generated', $row->status);
        $this->assertStringContainsString('Cancel rejected', $row->last_error);
    }

    // ------------------------------------------------------------------ PDF

    public function test_pdf_block_shows_irn_and_a_scannable_svg_qr_only_for_generated_invoices()
    {
        $this->assertNull(EInvoicePdf::forInvoice(1, 1));

        $this->svc->request(1, 1);
        $this->drain();
        $block = EInvoicePdf::forInvoice(1, 1);
        $this->assertSame(64, strlen($block['irn']));
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $block['qr']);

        $html = view('app.pdf.invoice.partials.einvoice', ['invoice' => (object) ['company_id' => 1, 'id' => 1]])->render();
        $this->assertStringContainsString($block['irn'], $html);
        $this->assertStringContainsString('E-Invoice (GST)', $html);
        $this->assertStringContainsString('data:image/svg+xml;base64,', $html);

        // tenant isolation: another company never sees this IRN on its documents
        $this->assertNull(EInvoicePdf::forInvoice(2, 1));
        $this->assertStringNotContainsString($block['irn'], view('app.pdf.invoice.partials.einvoice', ['invoice' => (object) ['company_id' => 2, 'id' => 1]])->render());

        // and the block renders into a real PDF through dompdf
        $dompdf = new \Dompdf\Dompdf();
        $dompdf->loadHtml('<html><body>'.$html.'</body></html>');
        $dompdf->render();
        $this->assertStringStartsWith('%PDF', $dompdf->output());

        // cancelled IRNs are not printed
        DB::table('gst_einvoices')->where('invoice_id', 1)->update(['status' => 'cancelled']);
        $this->assertNull(EInvoicePdf::forInvoice(1, 1));
    }

    // ------------------------------------------------------------------ tenancy, audit

    public function test_company_two_cannot_request_or_cancel_company_ones_invoice()
    {
        $this->enableGsp(2);
        $this->assertContains('invoice_not_found', $this->errorCodes(function () {
            $this->svc->request(2, 1);
        }));

        $this->svc->request(1, 1);
        $this->drain();
        $this->assertContains('not_cancellable', $this->errorCodes(function () {
            $this->svc->cancel(2, 1, '2', 'x');
        }));
        $this->assertNull($this->svc->find(2, 1));
    }

    public function test_every_state_change_is_audited_without_secrets_or_signed_documents()
    {
        $this->svc->request(1, 1);
        $this->drain();
        $this->svc->cancel(1, 1, '2', 'oops');
        $this->drain();

        $states = array_map(function ($a) {
            return ($a['new']['status'] ?? '?');
        }, $this->audit);
        $this->assertSame(['pending', 'generated', 'cancel_pending', 'cancelled'], $states);
        foreach ($this->audit as $a) {
            $this->assertSame(1, $a['companyId']);
            $this->assertSame('GstEInvoice', $a['type']);
            $blob = json_encode($a);
            $this->assertStringNotContainsString('S3cret-pw', $blob);
            $this->assertStringNotContainsString('eyJ', $blob, 'no JWTs in the audit trail');
        }
    }
}
