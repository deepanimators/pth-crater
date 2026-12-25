<?php

namespace Tests\Unit\Generated;

use Crater\Support\BillOfSupply;
use Crater\Support\EagerLoads;
use Crater\Support\Recipients;
use Crater\Support\RequestMemo;
use Illuminate\Http\Request;
use Tests\Support\SqliteTestCase;

/** Covers app/Support/{Recipients,RequestMemo,BillOfSupply,EagerLoads}.php */
class SupportTest extends SqliteTestCase
{
    public function test_recipients_parse_splits_dedupes_and_drops_invalid(): void
    {
        // duplicates collapse case-insensitively; the LAST spelling wins
        $this->assertSame(['A@X.com', 'b@y.com'], Recipients::parse('a@x.com, A@X.com; b@y.com  nope'));
        $this->assertSame(['a@x.com'], Recipients::parse(['a@x.com', '', 'bad']));
        $this->assertSame([], Recipients::parse(null));
    }

    public function test_recipients_invalid_lists_bad_entries(): void
    {
        $this->assertSame(['bad', 'x@'], Recipients::invalid('a@x.com, bad;x@'));
        $this->assertSame([], Recipients::invalid(['a@x.com']));
    }

    public function test_recipients_for_customer_uses_contacts_that_receive_emails(): void
    {
        $customer = (object) ['email' => 'c@x.com', 'contacts' => collect([
            (object) ['receive_emails' => true, 'email' => 'yes@x.com'],
            (object) ['receive_emails' => false, 'email' => 'no@x.com'],
            (object) ['receive_emails' => true, 'email' => 'C@x.com'],
        ])];
        $this->assertSame(['C@x.com', 'yes@x.com'], Recipients::forCustomer($customer));
    }

    public function test_request_memo_caches_forgets_and_puts(): void
    {
        $calls = 0;
        $f = function () use (&$calls) { return ++$calls; };
        $this->assertSame(1, RequestMemo::remember('k', $f));
        $this->assertSame(1, RequestMemo::remember('k', $f));
        $this->assertTrue(RequestMemo::has('k'));
        RequestMemo::forget('k');
        $this->assertFalse(RequestMemo::has('k'));
        $this->assertSame(2, RequestMemo::remember('k', $f));
        RequestMemo::put('z', null);
        $this->assertTrue(RequestMemo::has('z'));
        $this->assertNull(RequestMemo::get('z'));
        $this->assertNull(RequestMemo::get('missing'));
    }

    public function test_request_memo_caches_null_results(): void
    {
        $calls = 0;
        RequestMemo::remember('n', function () use (&$calls) { $calls++; return null; });
        RequestMemo::remember('n', function () use (&$calls) { $calls++; return null; });
        $this->assertSame(1, $calls);
    }

    public function test_bill_of_supply_strip_removes_tax_and_recomputes_totals(): void
    {
        $out = BillOfSupply::strip([
            'items' => [['tax' => 18, 'base_tax' => 18, 'taxes' => [['x']], 'price' => 100]],
            'taxes' => [['a']], 'tax' => 500, 'base_tax' => 500,
            'sub_total' => 10000, 'discount_val' => 1000, 'total' => 11800, 'base_total' => 1,
            'due_amount' => 11800, 'base_due_amount' => 1, 'exchange_rate' => 2,
        ]);
        $this->assertSame([], $out['taxes']);
        $this->assertSame(0, $out['tax']);
        $this->assertSame(0, $out['items'][0]['tax']);
        $this->assertSame([], $out['items'][0]['taxes']);
        $this->assertSame(9000, $out['total']);
        $this->assertSame(18000, $out['base_total']);
        $this->assertSame(9000, $out['due_amount']);
        $this->assertSame(18000, $out['base_due_amount']);
    }

    public function test_bill_of_supply_strip_leaves_payload_without_totals_alone(): void
    {
        $this->assertSame(['foo' => 1], BillOfSupply::strip(['foo' => 1]));
        $this->assertSame([['taxes' => [], 'tax' => 0, 'base_tax' => 0]], BillOfSupply::stripItems([['taxes' => [1]]]));
    }

    public function test_bill_of_supply_is_customer_and_apply_to_request(): void
    {
        $this->assertFalse(BillOfSupply::isBillOfSupplyCustomer(null));
        $id = \DB::table('customers')->insertGetId(['name' => 'BOS Co', 'company_id' => 1, 'document_type' => 'BILL_OF_SUPPLY']);
        $this->assertTrue(BillOfSupply::isBillOfSupplyCustomer($id));

        $req = Request::create('/x', 'POST', ['customer_id' => $id, 'tax' => 5, 'sub_total' => 100, 'items' => [['taxes' => [1]]]]);
        $this->assertTrue(BillOfSupply::applyToRequest($req));
        $this->assertSame(0, $req->input('tax'));
        $this->assertSame([BillOfSupply::WARNING], BillOfSupply::warnings($req));

        $plain = \DB::table('customers')->insertGetId(['name' => 'Inv Co', 'company_id' => 1, 'document_type' => 'INVOICE']);
        $req2 = Request::create('/x', 'POST', ['customer_id' => $plain, 'tax' => 5]);
        $this->assertFalse(BillOfSupply::applyToRequest($req2));
        $this->assertSame('5', (string) $req2->input('tax'));
        $this->assertSame([], BillOfSupply::warnings($req2));
    }

    public function test_bos_request_without_taxes_reports_no_warning(): void
    {
        $id = \DB::table('customers')->insertGetId(['name' => 'B', 'company_id' => 1, 'document_type' => 'BILL_OF_SUPPLY']);
        $req = Request::create('/x', 'POST', ['customer_id' => $id, 'tax' => 0, 'items' => [['tax' => 0]]]);
        $this->assertFalse(BillOfSupply::applyToRequest($req));
        $this->assertSame([], BillOfSupply::warnings($req));
    }

    public function test_eager_loads_prefixes(): void
    {
        $this->assertContains('customer.currency', EagerLoads::customer());
        $this->assertContains('x.contacts', EagerLoads::customer('x'));
        $this->assertContains('invoice.customer.media', EagerLoads::invoice());
        $this->assertContains('items.taxes.taxType', EagerLoads::invoiceDetail());
        $this->assertSame(EagerLoads::invoiceDetail(), EagerLoads::estimateDetail());
        foreach (['paymentDetail', 'expenseDetail', 'customerDetail', 'recurringInvoiceDetail'] as $m) {
            $this->assertNotEmpty(EagerLoads::$m());
        }
    }
}
