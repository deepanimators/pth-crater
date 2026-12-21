<?php

namespace Tests\Feature\ServiceApi;

use Crater\Support\Modules\ModuleGate;
use Illuminate\Support\Facades\DB;

class ServiceApiBillingTest extends ServiceApiTestCase
{
    // ------------------------------------------------------------------ customers

    public function test_customer_upsert_creates_then_updates_the_same_row()
    {
        $ref = $this->ref('hub:customer:');
        $body = ['name' => 'First Name', 'email' => 'a@example.test', 'document_type' => 'INVOICE', 'currency' => 'INR', 'state_code' => '29',
            'billing' => ['address_1' => '1 Road', 'city' => 'Bengaluru', 'state' => 'Karnataka', 'zip' => '560001', 'country_code' => 'IN']];

        $first = $this->api('PUT', '/api/v1/service/customers/by-ref/'.$ref, $body)->assertStatus(201)->assertJson(['external_ref' => $ref, 'created' => true]);
        $second = $this->api('PUT', '/api/v1/service/customers/by-ref/'.$ref, ['name' => 'Renamed', 'document_type' => 'BILL_OF_SUPPLY'] + $body)
            ->assertStatus(200)->assertJson(['created' => false]);

        $this->assertSame($first->json('id'), $second->json('id'));
        $row = DB::table('customers')->where('id', $first->json('id'))->first();
        $this->assertSame('Renamed', $row->name);
        $this->assertSame('BILL_OF_SUPPLY', $row->document_type);
        $this->assertSame(static::$companyId, (int) $row->company_id);
        $this->assertSame(1, DB::table('customers')->where('company_id', static::$companyId)->where('external_ref', $ref)->count());
        $this->assertSame(1, DB::table('addresses')->where('customer_id', $row->id)->where('type', 'billing')->count());
    }

    public function test_customer_validation_errors_are_structured()
    {
        $this->api('PUT', '/api/v1/service/customers/by-ref/hub:customer:bad', ['name' => 'x', 'document_type' => 'INVOICE', 'currency' => 'INR', 'gstin' => '33AAAAA0000A1Z1'])
            ->assertStatus(422)->assertJson(['error' => 'validation_failed']);
        $this->api('PUT', '/api/v1/service/customers/by-ref/hub:customer:bad', ['document_type' => 'NOPE'])
            ->assertStatus(422)->assertJson(['error' => 'validation_failed'])->assertJsonStructure(['error', 'message', 'details' => ['errors']]);
    }

    // ------------------------------------------------------------------ invoices

    public function test_intra_state_invoice_is_numbered_server_side_posted_and_complete()
    {
        $cust = $this->customer();
        $body = $this->invoiceBody($cust);
        $res = $this->api('POST', '/api/v1/service/invoices', $body, 'all')->assertStatus(201);

        $this->assertMatchesRegularExpression('#^INV-\d{6}/\d{2}/\d{4}$#', $res->json('number'));
        $res->assertJson(['sub_total' => 100000, 'tax_total' => 18000, 'total' => 118000, 'due_amount' => 118000, 'external_ref' => $body['external_ref'], 'replayed' => false, 'status' => 'SENT', 'paid_status' => 'UNPAID']);

        $inv = DB::table('invoices')->find($res->json('id'));
        $this->assertSame('33', $inv->place_of_supply);
        $this->assertSame(static::$companyId, (int) $inv->company_id);
        $taxes = DB::table('taxes')->join('invoice_items', 'invoice_items.id', '=', 'taxes.invoice_item_id')->where('invoice_items.invoice_id', $inv->id)->orderBy('taxes.name')->get(['taxes.name', 'taxes.amount']);
        $this->assertSame(['CGST 9%' => 9000, 'SGST 9%' => 9000], $taxes->pluck('amount', 'name')->map(function ($v) {
            return (int) $v;
        })->all());
        $this->assertSame('998314', DB::table('invoice_items')->where('invoice_id', $inv->id)->value('hsn_sac'));

        // accounting posting still happens through the existing PostingQueue (after the response)
        $this->assertSame(1, $this->postedFor('invoice', $inv->id));
    }

    public function test_client_cannot_choose_number_or_format()
    {
        $cust = $this->customer();
        $body = $this->invoiceBody($cust) + ['invoice_number' => 'HACK-1', 'format' => 'HACK{{SEQUENCE:3}}'];
        $res = $this->api('POST', '/api/v1/service/invoices?format=HACK', $body)->assertStatus(201);
        $this->assertStringStartsWith('INV-', $res->json('number'));
    }

    public function test_inter_state_invoice_uses_igst()
    {
        $cust = $this->customer('INVOICE', ['state_code' => '29']);
        $res = $this->api('POST', '/api/v1/service/invoices', $this->invoiceBody($cust, [], 100000, 1800, '29'))->assertStatus(201);
        $rows = DB::table('taxes')->join('invoice_items', 'invoice_items.id', '=', 'taxes.invoice_item_id')->where('invoice_items.invoice_id', $res->json('id'))->get(['taxes.name', 'taxes.amount']);
        $this->assertSame(['IGST 18%'], $rows->pluck('name')->all());
        $this->assertSame(18000, (int) $rows[0]->amount);
    }

    public function test_numbers_are_sequential_and_invoice_and_bill_of_supply_share_one_sequence()
    {
        $inv = $this->customer();
        $bos = $this->customer('BILL_OF_SUPPLY');
        $a = $this->api('POST', '/api/v1/service/invoices', $this->invoiceBody($inv))->json('number');
        $b = $this->api('POST', '/api/v1/service/invoices', $this->invoiceBody($bos, ['taxes' => [], 'tax_total' => 0, 'total' => 100000]))->json('number');
        $c = $this->api('POST', '/api/v1/service/invoices', $this->invoiceBody($inv))->json('number');

        $seq = function ($n) {
            return (int) substr($n, 4, 6);
        };
        $this->assertStringStartsWith('INV-', $a);
        $this->assertStringStartsWith('BOS-', $b);
        $this->assertSame($seq($a) + 1, $seq($b));
        $this->assertSame($seq($b) + 1, $seq($c));
    }

    public function test_bill_of_supply_carries_no_tax_and_tax_sent_for_it_is_a_mismatch()
    {
        $bos = $this->customer('BILL_OF_SUPPLY');
        $ok = $this->api('POST', '/api/v1/service/invoices', $this->invoiceBody($bos, ['taxes' => [], 'tax_total' => 0, 'total' => 100000]))->assertStatus(201);
        $this->assertSame(0, DB::table('taxes')->join('invoice_items', 'invoice_items.id', '=', 'taxes.invoice_item_id')->where('invoice_items.invoice_id', $ok->json('id'))->count());
        $ok->assertJson(['tax_total' => 0, 'total' => 100000]);

        $this->api('POST', '/api/v1/service/invoices', $this->invoiceBody($bos))->assertStatus(422)->assertJson(['error' => 'total_mismatch']);
    }

    public function test_export_with_place_of_supply_96_igst_and_export_bill_of_supply()
    {
        $exp = $this->customer('INVOICE', ['gst_treatment' => 'OVERSEAS', 'state_code' => null, 'billing' => ['country_code' => 'US']]);
        $res = $this->api('POST', '/api/v1/service/invoices', $this->invoiceBody($exp, [], 100000, 1800, '96'))->assertStatus(201);
        $this->assertSame('96', DB::table('invoices')->where('id', $res->json('id'))->value('place_of_supply'));

        $expBos = $this->customer('BILL_OF_SUPPLY', ['gst_treatment' => 'OVERSEAS', 'state_code' => null]);
        $this->api('POST', '/api/v1/service/invoices', $this->invoiceBody($expBos, ['taxes' => [], 'tax_total' => 0, 'total' => 100000], 100000, 1800, '96'))->assertStatus(201)->assertJson(['tax_total' => 0]);
    }

    public function test_total_mismatch_is_422_with_both_numbers()
    {
        $cust = $this->customer();
        $body = $this->invoiceBody($cust);
        $body['total'] += 100;

        $res = $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(422)->assertJson(['error' => 'total_mismatch']);
        $this->assertSame(118000, $res->json('details.expected.total'));
        $this->assertSame(118100, $res->json('details.received.total'));
        $this->assertSame(0, DB::table('invoices')->where('company_id', static::$companyId)->where('external_ref', $body['external_ref'])->count(), 'nothing is stored');
        $this->assertSame(0, DB::table('service_api_documents')->where('external_ref', $body['external_ref'])->count(), 'the claim is released so the Hub may fix and retry');
    }

    public function test_one_paisa_tax_rounding_is_accepted_stored_as_sent_and_audited()
    {
        $cust = $this->customer();
        // tax-inclusive gross 10000 @18%: taxable 8475, Hub tax 1525 (762+763); recompute from net gives 1526 (763+763)
        $body = $this->invoiceBody($cust, [
            'items' => [['name' => 'Inclusive item', 'sac_hsn' => '998314', 'quantity' => 1, 'unit_price' => 8475, 'tax_rate_bp' => 1800]],
            'taxes' => [['kind' => 'CGST', 'rate_bp' => 900, 'amount' => 762], ['kind' => 'SGST', 'rate_bp' => 900, 'amount' => 763]],
            'sub_total' => 8475, 'tax_total' => 1525, 'total' => 10000, 'paid' => $this->paid(10000),
        ]);
        $res = $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(201)->assertJson(['total' => 10000, 'tax_total' => 1525, 'due_amount' => 0, 'paid_status' => 'PAID']);

        $amounts = DB::table('taxes')->join('invoice_items', 'invoice_items.id', '=', 'taxes.invoice_item_id')->where('invoice_items.invoice_id', $res->json('id'))
            ->orderBy('taxes.name')->pluck('taxes.amount')->map(function ($v) {
                return (int) $v;
            })->all();
        $this->assertSame([762, 763], $amounts);
        $this->assertSame(1, (int) DB::table('service_api_audit')->where('external_ref', $body['external_ref'])->value('tax_rounding_adjust'));
    }

    public function test_two_paisa_drift_or_total_not_matching_the_gateway_charge_is_rejected()
    {
        $cust = $this->customer();
        $base = [
            'items' => [['name' => 'Inclusive item', 'sac_hsn' => '998314', 'quantity' => 1, 'unit_price' => 8475, 'tax_rate_bp' => 1800]],
            'sub_total' => 8475,
        ];
        $drift = $this->invoiceBody($cust, $base + ['taxes' => [['kind' => 'CGST', 'rate_bp' => 900, 'amount' => 761], ['kind' => 'SGST', 'rate_bp' => 900, 'amount' => 763]], 'tax_total' => 1524, 'total' => 9999]);
        $this->api('POST', '/api/v1/service/invoices', $drift)->assertStatus(422)->assertJson(['error' => 'total_mismatch']);

        $charged = $this->invoiceBody($cust, $base + ['taxes' => [['kind' => 'CGST', 'rate_bp' => 900, 'amount' => 762], ['kind' => 'SGST', 'rate_bp' => 900, 'amount' => 763]], 'tax_total' => 1525, 'total' => 10000, 'paid' => $this->paid(9999)]);
        $this->api('POST', '/api/v1/service/invoices', $charged)->assertStatus(422)->assertJson(['error' => 'total_mismatch']);
    }

    public function test_tax_split_mismatch_when_the_hub_chose_intra_for_an_inter_state_sale()
    {
        $cust = $this->customer('INVOICE', ['state_code' => '29']);
        $body = $this->invoiceBody($cust, [], 100000, 1800, '33'); // CGST+SGST sent, but place of supply 29 is inter-state
        $body['place_of_supply'] = '29';
        $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(422)->assertJson(['error' => 'tax_split_mismatch']);
    }

    public function test_unconfigured_tax_rate_is_tax_type_missing()
    {
        $cust = $this->customer();
        $body = $this->invoiceBody($cust, [], 100000, 1200);
        $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(422)->assertJson(['error' => 'tax_type_missing']);
    }

    public function test_unknown_customer_and_validation()
    {
        $this->api('POST', '/api/v1/service/invoices', $this->invoiceBody('hub:customer:nope'))->assertStatus(404)->assertJson(['error' => 'customer_not_found']);
        $this->api('POST', '/api/v1/service/invoices', ['external_ref' => 'x'])->assertStatus(422)->assertJson(['error' => 'validation_failed']);
    }

    // ------------------------------------------------------------------ dedupe / idempotency

    public function test_same_external_ref_and_body_replays_the_existing_invoice()
    {
        $cust = $this->customer();
        $body = $this->invoiceBody($cust);

        $first = $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(201);
        // a NEW Idempotency-Key (the 24 h window may be gone): durable dedupe by external_ref must still hold
        $second = $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(200)->assertJson(['replayed' => true]);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame($first->json('number'), $second->json('number'));
        $this->assertSame(1, DB::table('invoices')->where('company_id', static::$companyId)->where('external_ref', $body['external_ref'])->count());
    }

    public function test_same_idempotency_key_replays_the_stored_response()
    {
        $cust = $this->customer();
        $body = $this->invoiceBody($cust);
        $first = $this->api('POST', '/api/v1/service/invoices', $body, 'all', ['Idempotency-Key' => 'idem-key-aaaa1111'])->assertStatus(201);
        $second = $this->api('POST', '/api/v1/service/invoices', $body, 'all', ['Idempotency-Key' => 'idem-key-aaaa1111'])->assertStatus(201)->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json('number'), $second->json('number'));

        // same key, different request -> the existing middleware's 422
        $this->api('POST', '/api/v1/service/invoices', $this->invoiceBody($cust), 'all', ['Idempotency-Key' => 'idem-key-aaaa1111'])->assertStatus(422)->assertJson(['error' => 'idempotency_key_reused']);
    }

    public function test_same_external_ref_with_a_different_body_is_409_with_the_existing_id()
    {
        $cust = $this->customer();
        $body = $this->invoiceBody($cust);
        $first = $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(201);

        $other = $this->invoiceBody($cust, ['external_ref' => $body['external_ref']], 200000);
        $res = $this->api('POST', '/api/v1/service/invoices', $other)->assertStatus(409)->assertJson(['error' => 'external_ref_conflict']);
        $this->assertSame($first->json('id'), $res->json('details.existing_id'));
    }

    public function test_the_external_ref_unique_index_is_the_last_line_of_defence()
    {
        $cust = $this->customer();
        $res = $this->api('POST', '/api/v1/service/invoices', $this->invoiceBody($cust))->assertStatus(201);
        $row = (array) DB::table('invoices')->find($res->json('id'));
        unset($row['id']);
        $row['invoice_number'] = 'DUP-'.bin2hex(random_bytes(3));

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('invoices')->insert($row);
    }

    // ------------------------------------------------------------------ payments

    public function test_inline_paid_records_the_payment_and_posts_both_documents()
    {
        $cust = $this->customer();
        $gw = 'pay_'.bin2hex(random_bytes(5));
        $res = $this->api('POST', '/api/v1/service/invoices', $this->invoiceBody($cust, ['paid' => $this->paid(118000, $gw)]))->assertStatus(201)
            ->assertJson(['due_amount' => 0, 'paid_status' => 'PAID', 'status' => 'COMPLETED']);

        $pay = DB::table('payments')->where('company_id', static::$companyId)->where('invoice_id', $res->json('id'))->first();
        $this->assertSame('hub:payment:'.$gw, $pay->external_ref);
        $this->assertSame(118000, (int) $pay->amount);
        $this->assertMatchesRegularExpression('#^PAY-\d{6}$#', $pay->payment_number);
        $this->assertSame('Razorpay', DB::table('payment_methods')->where('id', $pay->payment_method_id)->value('name'));

        $this->assertSame(1, $this->postedFor('invoice', $res->json('id')));
        $this->assertSame(1, $this->postedFor('payment', $pay->id), 'the payment auto-posts to the ledger');

        // the same payment through the dedicated endpoint replays instead of duplicating
        $again = $this->api('POST', '/api/v1/service/invoices/'.$res->json('id').'/payments', ['amount' => 118000, 'method' => 'razorpay', 'gateway_payment_id' => $gw, 'paid_at' => json_decode(json_encode($this->paid(1)), true)['paid_at']]);
        $this->assertContains($again->getStatusCode(), [200, 409]);
        $this->assertSame(1, DB::table('payments')->where('company_id', static::$companyId)->where('external_ref', 'hub:payment:'.$gw)->count());
    }

    public function test_payment_endpoint_partial_then_rest_and_overpayment_refused()
    {
        $cust = $this->customer();
        $inv = $this->api('POST', '/api/v1/service/invoices', $this->invoiceBody($cust))->assertStatus(201);
        $url = '/api/v1/service/invoices/'.$inv->json('id').'/payments';

        $p1 = $this->paid(50000);
        $this->api('POST', $url, $p1)->assertStatus(201)->assertJson(['amount' => 50000, 'invoice' => ['paid_status' => 'PARTIALLY_PAID', 'due_amount' => 68000]]);
        $this->api('POST', $url, $p1)->assertStatus(200)->assertJson(['replayed' => true]);
        $this->assertSame(1, DB::table('payments')->where('invoice_id', $inv->json('id'))->count());

        $this->api('POST', $url, $this->paid(68001))->assertStatus(422)->assertJson(['error' => 'exceeds_due']);
        $this->api('POST', $url, $this->paid(68000))->assertStatus(201)->assertJson(['invoice' => ['paid_status' => 'PAID', 'due_amount' => 0]]);
        $this->api('POST', '/api/v1/service/invoices/99999999/payments', $this->paid(1))->assertStatus(404)->assertJson(['error' => 'invoice_not_found']);
    }

    // ------------------------------------------------------------------ credit notes

    protected function paidInvoice(int $price = 100000): array
    {
        $cust = $this->customer();
        $body = $this->invoiceBody($cust, [], $price);
        $body['paid'] = $this->paid($body['total']);
        $inv = $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(201);

        return [$body, $inv->json()];
    }

    protected function refundBody(string $invoiceRef, int $amount, ?int $refund = null, array $over = []): array
    {
        return $over + [
            'external_ref' => $this->ref('hub:refund:'), 'invoice_ref' => $invoiceRef, 'amount' => $amount, 'reason_code' => 'SERVICE_CANCELLED', 'reason' => 'Customer cancelled',
            'refund' => ['amount' => $refund ?? $amount, 'method' => 'razorpay', 'gateway_refund_id' => 'rfnd_'.bin2hex(random_bytes(5)), 'refunded_at' => now()->toIso8601String()],
        ];
    }

    public function test_full_refund_creates_a_linked_credit_note_with_tax_split_refund_and_ledger_entries()
    {
        [$inv, $inv_] = $this->paidInvoice();
        $this->assertFalse(ModuleGate::allows('accounting', static::$companyId), 'no accounting licence for this company: the service call must not need one');

        $res = $this->api('POST', '/api/v1/service/credit-notes', $this->refundBody($inv['external_ref'], 118000))->assertStatus(201);
        $this->assertMatchesRegularExpression('#^CN-\d{6}/\d{2}/\d{4}$#', $res->json('number'));
        $res->assertJson(['total' => 118000, 'invoice_id' => $inv_['id'], 'invoice_number' => $inv_['number'], 'replayed' => false]);

        $note = DB::table('sales_notes')->find($res->json('id'));
        $this->assertSame([100000, 9000, 9000, 0], [(int) $note->sub_total, (int) $note->cgst_amount, (int) $note->sgst_amount, (int) $note->igst_amount]);
        $this->assertSame($inv_['id'], (int) $note->invoice_id);
        $this->assertSame($inv_['number'], $note->original_invoice_number);

        $refund = DB::table('credit_settlements')->where('source_type', 'credit_note')->where('source_id', $note->id)->where('kind', 'REFUND')->first();
        $this->assertSame(118000, (int) $refund->amount);
        $this->assertSame(0, (int) DB::table('sales_notes')->where('id', $note->id)->value('balance'));
        $this->assertSame(1, $this->postedFor('sales_note', $note->id));
        $this->assertSame(1, $this->postedFor('credit_settlement', $refund->id));
    }

    public function test_partial_credit_note_splits_tax_pro_rata_to_the_paisa()
    {
        [$inv] = $this->paidInvoice();
        $res = $this->api('POST', '/api/v1/service/credit-notes', $this->refundBody($inv['external_ref'], 59000))->assertStatus(201)->assertJson(['total' => 59000]);
        $n = DB::table('sales_notes')->find($res->json('id'));
        $this->assertSame([50000, 4500, 4500], [(int) $n->sub_total, (int) $n->cgst_amount, (int) $n->sgst_amount]);

        $odd = $this->api('POST', '/api/v1/service/credit-notes', $this->refundBody($inv['external_ref'], 12345))->assertStatus(201)->assertJson(['total' => 12345]);
        $n2 = DB::table('sales_notes')->find($odd->json('id'));
        $this->assertSame(12345, (int) $n2->sub_total + (int) $n2->cgst_amount + (int) $n2->sgst_amount + (int) $n2->igst_amount);
        $this->assertLessThanOrEqual(1, abs((int) $n2->cgst_amount - (int) $n2->sgst_amount));
    }

    public function test_inter_state_credit_note_uses_igst()
    {
        $cust = $this->customer('INVOICE', ['state_code' => '29']);
        $body = $this->invoiceBody($cust, [], 100000, 1800, '29');
        $body['paid'] = $this->paid(118000);
        $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(201);
        $res = $this->api('POST', '/api/v1/service/credit-notes', $this->refundBody($body['external_ref'], 118000))->assertStatus(201);
        $n = DB::table('sales_notes')->find($res->json('id'));
        $this->assertSame([18000, 0, 0], [(int) $n->igst_amount, (int) $n->cgst_amount, (int) $n->sgst_amount]);
    }

    public function test_credit_note_by_items()
    {
        [$inv] = $this->paidInvoice();
        $body = $this->refundBody($inv['external_ref'], 0, 59000);
        unset($body['amount']);
        $body['items'] = [['name' => 'Partial', 'sac_hsn' => '998314', 'quantity' => 1, 'unit_price' => 50000, 'tax_rate_bp' => 1800]];
        $res = $this->api('POST', '/api/v1/service/credit-notes', $body)->assertStatus(201)->assertJson(['total' => 59000]);
        $this->assertSame(4500, (int) DB::table('sales_notes')->where('id', $res->json('id'))->value('cgst_amount'));
    }

    public function test_over_credit_and_over_refund_are_422_exceeds_invoice()
    {
        [$inv] = $this->paidInvoice();
        $this->api('POST', '/api/v1/service/credit-notes', $this->refundBody($inv['external_ref'], 118001))->assertStatus(422)->assertJson(['error' => 'exceeds_invoice']);
        $this->api('POST', '/api/v1/service/credit-notes', $this->refundBody($inv['external_ref'], 100000, 118000))->assertStatus(422)->assertJson(['error' => 'exceeds_invoice']);

        $this->api('POST', '/api/v1/service/credit-notes', $this->refundBody($inv['external_ref'], 100000))->assertStatus(201);
        $res = $this->api('POST', '/api/v1/service/credit-notes', $this->refundBody($inv['external_ref'], 18001))->assertStatus(422)->assertJson(['error' => 'exceeds_invoice']);
        $this->assertSame(18000, $res->json('details.creditable'));
        // the refund cannot exceed the cash still refundable (paid 118000 - refunded 100000)
        $this->api('POST', '/api/v1/service/credit-notes', $this->refundBody($inv['external_ref'], 18000, 18001))->assertStatus(422);
        $this->api('POST', '/api/v1/service/credit-notes', $this->refundBody($inv['external_ref'], 18000))->assertStatus(201);
        $this->api('POST', '/api/v1/service/credit-notes', $this->refundBody($inv['external_ref'], 1))->assertStatus(422)->assertJson(['error' => 'exceeds_invoice']);
    }

    public function test_credit_note_on_unpaid_invoice_reduces_the_receivable()
    {
        $cust = $this->customer();
        $body = $this->invoiceBody($cust);
        $inv = $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(201);
        $cn = $this->refundBody($body['external_ref'], 18000);
        unset($cn['refund']);
        $this->api('POST', '/api/v1/service/credit-notes', $cn)->assertStatus(201);
        $this->assertSame(100000, (int) DB::table('invoices')->where('id', $inv->json('id'))->value('due_amount'));
    }

    public function test_credit_note_dedupe_replay_and_conflict_and_unknown_invoice()
    {
        [$inv] = $this->paidInvoice();
        $body = $this->refundBody($inv['external_ref'], 59000);
        $first = $this->api('POST', '/api/v1/service/credit-notes', $body)->assertStatus(201);
        $second = $this->api('POST', '/api/v1/service/credit-notes', $body)->assertStatus(200)->assertJson(['replayed' => true]);
        $this->assertSame($first->json('number'), $second->json('number'));
        $this->assertSame(1, DB::table('sales_notes')->where('company_id', static::$companyId)->where('external_ref', $body['external_ref'])->count());
        $this->assertSame(1, DB::table('credit_settlements')->where('source_id', $first->json('id'))->where('kind', 'REFUND')->count());

        $this->api('POST', '/api/v1/service/credit-notes', ['amount' => 1000] + $body)->assertStatus(409)->assertJson(['error' => 'external_ref_conflict']);
        $this->api('POST', '/api/v1/service/credit-notes', $this->refundBody('hub:order:missing', 100))->assertStatus(404)->assertJson(['error' => 'invoice_not_found']);
        $this->api('POST', '/api/v1/service/credit-notes', ['external_ref' => 'hub:refund:x1234', 'invoice_ref' => $inv['external_ref'], 'reason_code' => 'OTHER'])->assertStatus(422);
    }

    // ------------------------------------------------------------------ documents + PDF

    public function test_document_lookup_lists_payments_and_credit_notes()
    {
        [$inv, $res] = $this->paidInvoice();
        $cn = $this->api('POST', '/api/v1/service/credit-notes', $this->refundBody($inv['external_ref'], 59000))->assertStatus(201);

        $doc = $this->api('GET', '/api/v1/service/documents/'.rawurlencode($inv['external_ref']))->assertOk()
            ->assertJson(['kind' => 'invoice', 'number' => $res['number'], 'total' => 118000])->json();
        $this->assertCount(1, $doc['payments']);
        $this->assertSame($cn->json('number'), $doc['credit_notes'][0]['number']);
        $this->assertStringContainsString('/api/v1/service/pdf/invoice/', $doc['pdf_url']);

        $this->api('GET', '/api/v1/service/documents/'.rawurlencode($cn->json('external_ref')))->assertOk()->assertJson(['kind' => 'credit_note', 'invoice_external_ref' => $inv['external_ref']]);
        $this->api('GET', '/api/v1/service/documents/hub:order:none')->assertStatus(404)->assertJson(['error' => 'document_not_found']);
    }

    public function test_documents_list_filters_by_prefix_and_paginates_for_reconciliation()
    {
        $cust = $this->customer();
        $prefix = 'hubrecon'.bin2hex(random_bytes(3)).':';
        foreach (range(1, 3) as $i) {
            $this->api('POST', '/api/v1/service/invoices', $this->invoiceBody($cust, ['external_ref' => $prefix.$i]))->assertStatus(201);
        }
        $this->api('POST', '/api/v1/service/invoices', $this->invoiceBody($cust, ['external_ref' => 'other:'.$prefix.'9']))->assertStatus(201);

        $page1 = $this->api('GET', '/api/v1/service/documents?limit=2&external_ref_prefix='.urlencode($prefix).'&since='.urlencode(now()->subHour()->toIso8601String()))->assertOk();
        $this->assertCount(2, $page1->json('data'));
        $this->assertNotNull($page1->json('next_cursor'));

        $page2 = $this->api('GET', '/api/v1/service/documents?limit=2&external_ref_prefix='.urlencode($prefix).'&cursor='.urlencode($page1->json('next_cursor')))->assertOk();
        $this->assertCount(1, $page2->json('data'));
        $this->assertNull($page2->json('next_cursor'));

        $refs = array_merge(array_column($page1->json('data'), 'external_ref'), array_column($page2->json('data'), 'external_ref'));
        $this->assertSame([$prefix.'1', $prefix.'2', $prefix.'3'], $refs);
        $this->assertSame(['kind', 'id', 'external_ref', 'number', 'total', 'status', 'created_at'], array_keys($page1->json('data')[0]));

        $this->api('GET', '/api/v1/service/documents?limit=201')->assertStatus(422);
    }

    public function test_signed_pdf_link_serves_one_document_and_rejects_tamper_and_expiry()
    {
        [$inv, $res] = $this->paidInvoice();
        $link = $this->api('GET', '/api/v1/service/documents/'.rawurlencode($inv['external_ref']).'/pdf-link?ttl=900')->assertOk();
        $this->assertGreaterThan(time(), strtotime($link->json('expires_at')));
        $path = substr($link->json('url'), strlen('http://crater.test'));

        $pdf = $this->get($path)->assertOk();
        $this->assertStringStartsWith('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        // tampered: other document id, other expiry, mangled signature
        $this->get(str_replace('/invoice/'.$res['id'], '/invoice/'.($res['id'] + 1), $path))->assertStatus(403);
        $this->get(preg_replace('/expires=\d+/', 'expires='.(time() + 99999), $path))->assertStatus(403);
        $this->get(preg_replace('/sig=./', 'sig=Z', $path))->assertStatus(403);
        $this->get('/api/v1/service/pdf/invoice/'.$res['id'])->assertStatus(403);

        // out-of-range ttl
        $this->api('GET', '/api/v1/service/documents/'.rawurlencode($inv['external_ref']).'/pdf-link?ttl=86401')->assertStatus(422);
        $this->api('GET', '/api/v1/service/documents/'.rawurlencode($inv['external_ref']).'/pdf-link?ttl=0')->assertStatus(422);

        // expired link
        $short = $this->api('GET', '/api/v1/service/documents/'.rawurlencode($inv['external_ref']).'/pdf-link?ttl=1')->assertOk();
        sleep(3);
        $this->get(substr($short->json('url'), strlen('http://crater.test')))->assertStatus(410);
    }

    public function test_credit_note_pdf_link()
    {
        [$inv] = $this->paidInvoice();
        $cn = $this->api('POST', '/api/v1/service/credit-notes', $this->refundBody($inv['external_ref'], 59000))->assertStatus(201);
        $link = $this->api('GET', '/api/v1/service/documents/'.rawurlencode($cn->json('external_ref')).'/pdf-link')->assertOk();
        $this->assertStringStartsWith('%PDF', $this->get(substr($link->json('url'), strlen('http://crater.test')))->assertOk()->getContent());
    }

    // ------------------------------------------------------------------ regression

    public function test_existing_routes_and_idempotency_coverage_are_unchanged()
    {
        $this->getJson('/api/v1/invoices')->assertStatus(401);
        $this->getJson('/api/v1/customers')->assertStatus(401);
        $this->assertContains($this->get('/login')->getStatusCode(), [200, 302]);

        $paths = \Crater\Http\Middleware\IdempotencyKey::PATHS;
        foreach (['api/v1/invoices', 'api/v1/payments', 'api/v1/customers', 'api/v1/expenses'] as $old) {
            $this->assertContains($old, $paths);
        }

        // the admin API does not accept service keys, the service API does not accept sessions
        $this->actingAs(\Crater\Models\User::find(static::$ownerId), 'sanctum')->getJson('/api/v1/service/ping')->assertStatus(401);
    }
}
