<?php

namespace Tests\Unit\Inventory;

use Illuminate\Support\Facades\DB;
use Modules\Inventory\Services\InventoryException;
use Modules\Inventory\Services\InventoryReportService;

class StockServiceTest extends InventoryTestCase
{
    protected function receive(int $item, int $wh, $qty, int $total, string $date = '2026-01-10', array $extra = []): object
    {
        return $this->stock()->receipt(1, ['inventory_item_id' => $item, 'warehouse_id' => $wh, 'qty' => $qty, 'total_cost' => $total, 'date' => $date] + $extra);
    }

    protected function issue(int $item, int $wh, $qty, string $date = '2026-02-01', array $extra = []): object
    {
        return $this->stock()->issue(1, ['inventory_item_id' => $item, 'warehouse_id' => $wh, 'qty' => $qty, 'date' => $date] + $extra);
    }

    public function test_weighted_average_valuation_and_cogs_journal()
    {
        $wh = $this->warehouse();
        [, $item] = $this->stockItem();

        $this->receive($item, $wh, 10, 1000);          // 10 @ 100
        $this->receive($item, $wh, 10, 2000, '2026-01-20');   // 10 @ 200 -> avg 150
        $m = $this->issue($item, $wh, 5);

        $this->assertSame(-750, (int) $m->value);
        $this->assertSame(['qty' => 15.0, 'value' => 2250], $this->balance($item, $wh));

        // receipts: Dr Inventory / Cr GRNI ; issue: Dr COGS / Cr Inventory -> asset = 3000 - 750
        $this->assertSame(2250, $this->ledger->net(1, '1400'));
        $this->assertSame(-3000, $this->ledger->net(1, '2150'));
        $this->assertSame(750, $this->ledger->net(1, '5100'));

        // issuing everything empties the value exactly (no rounding residue)
        $this->issue($item, $wh, 15, '2026-02-02');
        $this->assertSame(['qty' => 0.0, 'value' => 0], $this->balance($item, $wh));
        $this->assertSame(0, $this->ledger->net(1, '1400'));
        $this->assertSame(3000, $this->ledger->net(1, '5100'));
    }

    public function test_fifo_consumes_oldest_layers_first()
    {
        $this->setting(1, 'inventory_valuation_method', 'FIFO');
        $wh = $this->warehouse();
        [, $item] = $this->stockItem();

        $this->receive($item, $wh, 10, 1000);
        $this->receive($item, $wh, 10, 2000, '2026-01-20');

        $this->assertSame(-500, (int) $this->issue($item, $wh, 5)->value);                   // 5 @ 100
        $this->assertSame(-1500, (int) $this->issue($item, $wh, 10, '2026-02-02')->value);   // 5 @ 100 + 5 @ 200
        $this->assertSame(['qty' => 5.0, 'value' => 1000], $this->balance($item, $wh));
    }

    public function test_negative_stock_policy()
    {
        $wh = $this->warehouse();
        [, $item] = $this->stockItem();
        $this->receive($item, $wh, 2, 200);

        try {
            $this->issue($item, $wh, 3);
            $this->fail('issue beyond stock must be blocked by default');
        } catch (InventoryException $e) {
            $this->assertStringContainsString('Insufficient stock for Widget', $e->getMessage());
        }
        $this->assertSame(['qty' => 2.0, 'value' => 200], $this->balance($item, $wh));      // nothing changed
        $this->assertSame(1, DB::table('inventory_movements')->count());

        $this->setting(1, 'inventory_negative_stock', 'allow');
        $m = $this->issue($item, $wh, 3);                                                    // 2 @ 100 + 1 shortfall @ last cost 100
        $this->assertSame(-300, (int) $m->value);
        $this->assertEquals(-1.0, $this->balance($item, $wh)['qty']);

        // new stock first covers the negative quantity
        $this->receive($item, $wh, 4, 800, '2026-03-01');
        $this->assertEquals(3.0, $this->balance($item, $wh)['qty']);
        $this->assertEquals(3.0, (float) DB::table('inventory_layers')->sum('qty_remaining'));
    }

    public function test_transfer_moves_cost_without_a_ledger_entry_and_preserves_fifo_dates()
    {
        $this->setting(1, 'inventory_valuation_method', 'FIFO');
        $a = $this->warehouse(1, 'A');
        $b = $this->warehouse(1, 'B', false);
        [, $item] = $this->stockItem();
        $this->receive($item, $a, 10, 1000, '2026-01-01');
        $this->receive($item, $a, 10, 2000, '2026-01-15');
        $entriesBefore = count($this->ledger->entries);

        [$out, $in] = $this->stock()->transfer(1, ['inventory_item_id' => $item, 'from_warehouse_id' => $a, 'to_warehouse_id' => $b, 'qty' => 15, 'date' => '2026-02-01']);

        $this->assertSame(-2000, (int) $out->value);                // 10 @ 100 + 5 @ 200
        $this->assertSame(2000, (int) $in->value);
        $this->assertSame(['qty' => 5.0, 'value' => 1000], $this->balance($item, $a));
        $this->assertSame(['qty' => 15.0, 'value' => 2000], $this->balance($item, $b));
        $this->assertCount($entriesBefore, $this->ledger->entries);

        $dates = DB::table('inventory_layers')->where('warehouse_id', $b)->orderBy('received_date')->pluck('received_date')->all();
        $this->assertSame(['2026-01-01', '2026-01-15'], $dates);

        $this->expectException(InventoryException::class);
        $this->stock()->transfer(1, ['inventory_item_id' => $item, 'from_warehouse_id' => $a, 'to_warehouse_id' => $a, 'qty' => 1]);
    }

    public function test_adjustments_post_against_the_adjustment_account()
    {
        $wh = $this->warehouse();
        [, $item] = $this->stockItem();
        $this->setting(1, 'inventory_adjustment_account', '5900');
        $this->receive($item, $wh, 10, 1000);

        $loss = $this->stock()->adjust(1, ['inventory_item_id' => $item, 'warehouse_id' => $wh, 'qty_delta' => -2, 'date' => '2026-02-01']);
        $this->assertSame(-200, (int) $loss->value);
        $this->assertSame(200, $this->ledger->net(1, '5900'));
        $this->assertSame(800, $this->ledger->net(1, '1400'));   // 1000 receipt - 200 loss

        $gain = $this->stock()->adjust(1, ['inventory_item_id' => $item, 'warehouse_id' => $wh, 'qty_delta' => 1, 'unit_cost' => 120, 'date' => '2026-02-02']);
        $this->assertSame(120, (int) $gain->value);
        $this->assertSame(80, $this->ledger->net(1, '5900'));
        $this->assertSame(['qty' => 9.0, 'value' => 920], $this->balance($item, $wh));
    }

    public function test_reversal_restores_layers_balances_and_clears_the_journal()
    {
        $this->setting(1, 'inventory_valuation_method', 'FIFO');
        $wh = $this->warehouse();
        [, $item] = $this->stockItem();
        $r1 = $this->receive($item, $wh, 10, 1000);
        $this->receive($item, $wh, 10, 2000, '2026-01-20');
        $issue = $this->issue($item, $wh, 12);                         // 10 @ 100 + 2 @ 200 = 1400

        $this->stock()->reverse(1, (int) $issue->id);
        $this->assertSame(['qty' => 20.0, 'value' => 3000], $this->balance($item, $wh));
        $this->assertSame(0, $this->ledger->net(1, '5100'));
        $this->assertEquals(20.0, (float) DB::table('inventory_layers')->sum('qty_remaining'));

        $again = $this->issue($item, $wh, 12, '2026-02-02');           // FIFO cost is identical after the restore
        $this->assertSame(-1400, (int) $again->value);

        try {
            $this->stock()->reverse(1, (int) $r1->id);
            $this->fail('a receipt that was already consumed cannot be reversed');
        } catch (InventoryException $e) {
            $this->assertStringContainsString('already been used', $e->getMessage());
        }

        $this->expectException(InventoryException::class);
        $this->stock()->reverse(1, (int) $issue->id);                  // double reversal
    }

    public function test_period_lock_blocks_post_and_reverse()
    {
        $wh = $this->warehouse();
        [, $item] = $this->stockItem();
        $m = $this->receive($item, $wh, 5, 500, '2026-01-05');
        $this->setting(1, 'accounting_lock_date', '2026-01-31');

        foreach ([
            function () use ($item, $wh) { $this->receive($item, $wh, 1, 100, '2026-01-31'); },
            function () use ($item, $wh) { $this->issue($item, $wh, 1, '2026-01-15'); },
            function () use ($m) { $this->stock()->reverse(1, (int) $m->id, '2026-02-10'); },     // original date is locked
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('locked period must reject');
            } catch (InventoryException $e) {
                $this->assertSame('Period is locked until 31/01/2026', $e->getMessage());
            }
        }

        $this->issue($item, $wh, 1, '2026-02-01');                     // after the lock date is fine
        $this->assertSame(['qty' => 4.0, 'value' => 400], $this->balance($item, $wh));
    }

    public function test_batches_use_earliest_expiry_first_and_serials_are_unique_and_tracked()
    {
        $wh = $this->warehouse();
        [, $batched] = $this->stockItem(1, 'Syrup', ['track_batches' => true]);
        $this->receive($batched, $wh, 5, 500, '2026-01-01', ['batch_no' => 'LATE', 'expiry_date' => '2027-12-31']);
        $this->receive($batched, $wh, 5, 500, '2026-01-02', ['batch_no' => 'SOON', 'expiry_date' => '2026-06-30']);

        $this->issue($batched, $wh, 3);
        $remaining = DB::table('inventory_layers as l')->join('inventory_batches as b', 'b.id', '=', 'l.batch_id')->pluck('l.qty_remaining', 'b.batch_no')->all();
        $this->assertEquals(2.0, $remaining['SOON']);
        $this->assertEquals(5.0, $remaining['LATE']);

        try {
            $this->receive($batched, $wh, 1, 100);                      // batch number is mandatory
            $this->fail('missing batch');
        } catch (InventoryException $e) {
            $this->assertStringContainsString('batch number is required', $e->getMessage());
        }

        [, $serial] = $this->stockItem(1, 'Laptop', ['track_serials' => true]);
        $this->receive($serial, $wh, 2, 2000, '2026-01-01', ['serials' => ['SN1', 'SN2']]);
        try {
            $this->receive($serial, $wh, 1, 1000, '2026-01-02', ['serials' => ['SN1']]);
            $this->fail('duplicate serial');
        } catch (InventoryException $e) {
            $this->assertStringContainsString('already in stock', $e->getMessage());
        }
        try {
            $this->receive($serial, $wh, 2, 2000, '2026-01-02', ['serials' => ['ONLY-ONE']]);
            $this->fail('serial count');
        } catch (InventoryException $e) {
            $this->assertStringContainsString('one distinct serial', $e->getMessage());
        }

        $issued = $this->issue($serial, $wh, 1, '2026-02-01', ['serials' => ['SN2']]);
        $this->assertSame('issued', DB::table('inventory_serials')->where('serial_no', 'SN2')->value('status'));
        $this->stock()->reverse(1, (int) $issued->id);
        $this->assertSame('in_stock', DB::table('inventory_serials')->where('serial_no', 'SN2')->value('status'));
    }

    public function test_reports_ledger_valuation_ageing_and_reorder()
    {
        $wh = $this->warehouse();
        [, $item] = $this->stockItem(1, 'Widget', ['reorder_level' => 12, 'reorder_qty' => 50]);
        $this->receive($item, $wh, 10, 1000, '2026-01-01');
        $this->receive($item, $wh, 10, 2000, '2026-03-01');
        $this->issue($item, $wh, 5, '2026-03-10');
        $reports = $this->app->make(InventoryReportService::class);

        $ledger = $reports->ledger(1, $item, $wh, '2026-02-01', '2026-12-31');
        $this->assertSame('10.0000', $ledger['opening']['qty']);
        $this->assertSame(1000, $ledger['opening']['value']);
        $this->assertCount(2, $ledger['rows']);
        $this->assertSame('15.0000', $ledger['closing']['qty']);
        $this->assertSame(2250, $ledger['closing']['value']);

        $valuation = $reports->valuation(1, '2026-12-31');
        $this->assertSame(2250, $valuation['total_value']);
        $this->assertSame('8471', $valuation['lines'][0]['hsn_sac']);
        $this->assertSame(1000, $reports->valuation(1, '2026-02-01')['total_value']);          // as-of date

        $ageing = $reports->ageing(1, '2026-03-31');
        $this->assertSame('5.0000', $ageing['totals']['61-90']['qty']);                          // Jan layer: 10 - 5 issued, 89 days old
        $this->assertSame('10.0000', $ageing['totals']['0-30']['qty']);                          // March layer, 30 days old

        $low = $reports->reorder(1);
        $this->assertCount(0, $low);                                                             // 15 on hand > 12
        $this->issue($item, $wh, 5, '2026-03-11');
        $this->assertCount(1, $reports->reorder(1));
    }

    public function test_tenant_isolation()
    {
        $wh1 = $this->warehouse(1);
        $wh2 = $this->warehouse(2);
        [, $item1] = $this->stockItem(1);
        [, $item2] = $this->stockItem(2, 'Gadget');

        foreach ([[$item2, $wh1], [$item1, $wh2]] as [$i, $w]) {
            try {
                $this->receive($i, $w, 1, 100);
                $this->fail('cross-tenant item/warehouse must be rejected');
            } catch (InventoryException $e) {
                $this->assertMatchesRegularExpression('/not found/', $e->getMessage());
            }
        }

        $this->stock()->receipt(2, ['inventory_item_id' => $item2, 'warehouse_id' => $wh2, 'qty' => 3, 'total_cost' => 300, 'date' => '2026-01-01']);
        $reports = $this->app->make(InventoryReportService::class);
        $this->assertSame(0, $reports->valuation(1)['total_value']);
        $this->assertSame(300, $reports->valuation(2)['total_value']);
        $this->assertSame(300, $this->ledger->net(2, '1400'));
        $this->assertSame(0, $this->ledger->net(1, '1400'));
    }
}
