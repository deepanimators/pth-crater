<?php

namespace Tests\Unit\Inventory;

use Illuminate\Support\Facades\DB;
use Modules\Inventory\Services\InventoryDocumentSync;

/** Invoice (COGS) and bill (purchase receipt) sync: idempotent, reversible, never fails the document. */
class InventorySyncTest extends InventoryTestCase
{
    protected function sync(): InventoryDocumentSync
    {
        return $this->app->make(InventoryDocumentSync::class);
    }

    protected function invoice(array $lines, string $status = 'SENT', string $date = '2026-02-10'): int
    {
        $id = DB::table('invoices')->insertGetId(['company_id' => 1, 'status' => $status, 'invoice_number' => 'INV-000001/02/2026', 'invoice_date' => $date]);
        foreach ($lines as [$itemId, $qty]) {
            DB::table('invoice_items')->insert(['invoice_id' => $id, 'company_id' => 1, 'item_id' => $itemId, 'quantity' => $qty]);
        }

        return $id;
    }

    public function test_invoice_posts_cogs_idempotently_and_follows_edits_and_drafts()
    {
        $wh = $this->warehouse();
        [$itemId, $item] = $this->stockItem();
        $this->stock()->receipt(1, ['inventory_item_id' => $item, 'warehouse_id' => $wh, 'qty' => 10, 'total_cost' => 1000, 'date' => '2026-01-01']);
        $inv = $this->invoice([[$itemId, 4], [999, 1]]);          // 999 = an item that is not stock tracked: ignored

        $this->assertSame('posted', $this->sync()->syncInvoice($inv, 1));
        $this->assertSame(['qty' => 6.0, 'value' => 600], $this->balance($item, $wh));
        $this->assertSame(400, $this->ledger->net(1, '5100'));
        $this->assertSame('unchanged', $this->sync()->syncInvoice($inv, 1));       // no double posting
        $this->assertSame(['qty' => 6.0, 'value' => 600], $this->balance($item, $wh));

        DB::table('invoice_items')->where('invoice_id', $inv)->where('item_id', $itemId)->update(['quantity' => 7]);
        $this->assertSame('posted', $this->sync()->syncInvoice($inv, 1));
        $this->assertSame(['qty' => 3.0, 'value' => 300], $this->balance($item, $wh));
        $this->assertSame(700, $this->ledger->net(1, '5100'));                      // one entry per source, replaced not added

        DB::table('invoices')->where('id', $inv)->update(['status' => 'DRAFT']);
        $this->assertSame('removed', $this->sync()->syncInvoice($inv, 1));
        $this->assertSame(['qty' => 10.0, 'value' => 1000], $this->balance($item, $wh));
        $this->assertSame(0, $this->ledger->net(1, '5100'));

        DB::table('invoices')->where('id', $inv)->delete();                          // deleted document
        $this->assertSame('unchanged', $this->sync()->syncInvoice($inv, 1));
    }

    public function test_insufficient_stock_blocks_the_sync_without_changing_anything()
    {
        $wh = $this->warehouse();
        [$itemId, $item] = $this->stockItem();
        $this->stock()->receipt(1, ['inventory_item_id' => $item, 'warehouse_id' => $wh, 'qty' => 2, 'total_cost' => 200, 'date' => '2026-01-01']);
        $inv = $this->invoice([[$itemId, 5]]);

        $this->assertSame('blocked', $this->sync()->syncInvoice($inv, 1));
        $this->assertSame(['qty' => 2.0, 'value' => 200], $this->balance($item, $wh));
        $this->assertSame(0, $this->ledger->net(1, '5100'));

        $this->stock()->receipt(1, ['inventory_item_id' => $item, 'warehouse_id' => $wh, 'qty' => 5, 'total_cost' => 500, 'date' => '2026-01-02']);
        $this->assertSame('posted', $this->sync()->syncInvoice($inv, 1));          // succeeds once stock exists (resync)
        $this->assertSame(['qty' => 2.0, 'value' => 200], $this->balance($item, $wh));
    }

    public function test_locked_period_blocks_invoice_sync()
    {
        $wh = $this->warehouse();
        [$itemId, $item] = $this->stockItem();
        $this->stock()->receipt(1, ['inventory_item_id' => $item, 'warehouse_id' => $wh, 'qty' => 5, 'total_cost' => 500, 'date' => '2026-01-01']);
        $this->setting(1, 'accounting_lock_date', '2026-02-28');
        $inv = $this->invoice([[$itemId, 1]], 'SENT', '2026-02-10');

        $this->assertSame('blocked', $this->sync()->syncInvoice($inv, 1));
        $this->assertSame(['qty' => 5.0, 'value' => 500], $this->balance($item, $wh));
    }

    public function test_bill_receipt_capitalises_stock_and_reclassifies_the_bill_expense()
    {
        $wh = $this->warehouse();
        [$itemId, $item] = $this->stockItem();
        $expense = (int) DB::table('accounts')->where('company_id', 1)->where('code', '5210')->value('id');
        $bill = DB::table('bills')->insertGetId(['company_id' => 1, 'status' => 'RECEIVED', 'bill_number' => 'BILL-1', 'bill_date' => '2026-01-05', 'base_discount_val' => 100]);
        DB::table('bill_items')->insert(['bill_id' => $bill, 'company_id' => 1, 'item_id' => $itemId, 'account_id' => $expense, 'quantity' => 10, 'base_total' => 1100]);

        $this->assertSame('posted', $this->sync()->syncBill($bill, 1));
        $this->assertSame(['qty' => 10.0, 'value' => 1000], $this->balance($item, $wh));          // 1100 less the 100 bill discount
        $this->assertSame(1000, $this->ledger->net(1, '1400'));
        $this->assertSame(-1000, $this->ledger->net(1, '5210'));                                    // expense booked by the bill is reclassified
        $this->assertSame(0, $this->ledger->net(1, '2150'));                                        // GRNI untouched for bill-linked receipts
        $this->assertSame('unchanged', $this->sync()->syncBill($bill, 1));

        DB::table('bills')->where('id', $bill)->update(['status' => 'DRAFT']);
        $this->assertSame('removed', $this->sync()->syncBill($bill, 1));
        $this->assertSame(['qty' => 0.0, 'value' => 0], $this->balance($item, $wh));
        $this->assertSame(0, $this->ledger->net(1, '1400'));
    }

    public function test_receipt_without_a_bill_goes_to_grni_and_accounts_are_created_on_demand()
    {
        DB::table('accounts')->where('code', '1400')->delete();
        DB::table('accounts')->where('code', '2150')->delete();
        $wh = $this->warehouse();
        [, $item] = $this->stockItem();

        $this->stock()->receipt(1, ['inventory_item_id' => $item, 'warehouse_id' => $wh, 'qty' => 2, 'total_cost' => 300, 'date' => '2026-01-01']);

        $this->assertSame(1, DB::table('accounts')->where('company_id', 1)->where('code', '1400')->count());
        $this->assertSame(1, DB::table('accounts')->where('company_id', 1)->where('code', '2150')->count());
        $this->assertSame(300, $this->ledger->net(1, '1400'));
        $this->assertSame(-300, $this->ledger->net(1, '2150'));
    }
}
