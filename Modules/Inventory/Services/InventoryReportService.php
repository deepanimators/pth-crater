<?php

namespace Modules\Inventory\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Read-only stock reports. Every query is scoped by company_id. Money is minor units, quantities decimal strings. */
class InventoryReportService
{
    /** Stock ledger of one item: opening balance, every movement with running qty / value, closing balance. */
    public function ledger(int $companyId, int $inventoryItemId, ?int $warehouseId = null, ?string $from = null, ?string $to = null): array
    {
        $base = function () use ($companyId, $inventoryItemId, $warehouseId) {
            return DB::table('inventory_movements')->where('company_id', $companyId)->where('inventory_item_id', $inventoryItemId)
                ->when($warehouseId, function ($q) use ($warehouseId) {
                    $q->where('warehouse_id', $warehouseId);
                });
        };

        $opening = $from ? $base()->where('movement_date', '<', $from)->selectRaw('COALESCE(SUM(qty),0) AS q, COALESCE(SUM(value),0) AS v')->first() : null;
        $qty = $opening ? StockService::e4($opening->q) : 0;
        $value = $opening ? (int) $opening->v : 0;
        $openQty = $qty;
        $openValue = $value;

        $rows = $base()
            ->when($from, function ($q) use ($from) {
                $q->where('movement_date', '>=', $from);
            })
            ->when($to, function ($q) use ($to) {
                $q->where('movement_date', '<=', $to);
            })
            ->orderBy('movement_date')->orderBy('id')->get();

        $out = [];
        foreach ($rows as $r) {
            $qty += StockService::e4($r->qty);
            $value += (int) $r->value;
            $out[] = [
                'id' => (int) $r->id, 'date' => (string) $r->movement_date, 'type' => $r->type, 'warehouse_id' => (int) $r->warehouse_id,
                'qty' => StockService::dec(StockService::e4($r->qty)), 'value' => (int) $r->value,
                'running_qty' => StockService::dec($qty), 'running_value' => $value,
                'reference' => $r->reference, 'source_type' => $r->source_type, 'source_id' => $r->source_id, 'reversed' => (bool) $r->reversed_at,
            ];
        }

        return [
            'opening' => ['qty' => StockService::dec($openQty), 'value' => $openValue],
            'rows' => $out,
            'closing' => ['qty' => StockService::dec($qty), 'value' => $value],
        ];
    }

    /** Quantity and value on hand per item and warehouse as of a date (from the movement history). */
    public function valuation(int $companyId, ?string $asOf = null, ?int $warehouseId = null): array
    {
        $asOf = $asOf ?: Carbon::today()->toDateString();

        $rows = DB::table('inventory_movements as m')
            ->join('inventory_items as s', 's.id', '=', 'm.inventory_item_id')
            ->join('items as i', 'i.id', '=', 's.item_id')
            ->join('inventory_warehouses as w', 'w.id', '=', 'm.warehouse_id')
            ->where('m.company_id', $companyId)->where('m.movement_date', '<=', $asOf)
            ->when($warehouseId, function ($q) use ($warehouseId) {
                $q->where('m.warehouse_id', $warehouseId);
            })
            ->groupBy('m.inventory_item_id', 'm.warehouse_id', 'i.name', 'i.hsn_sac', 's.sku', 'w.name')
            ->selectRaw('m.inventory_item_id, m.warehouse_id, i.name AS item_name, i.hsn_sac, s.sku, w.name AS warehouse_name, SUM(m.qty) AS qty, SUM(m.value) AS value')
            ->orderBy('i.name')->orderBy('w.name')->get();

        $lines = [];
        $total = 0;
        foreach ($rows as $r) {
            $qty = StockService::e4($r->qty);
            if ($qty === 0 && (int) $r->value === 0) {
                continue;
            }
            $lines[] = [
                'inventory_item_id' => (int) $r->inventory_item_id, 'item_name' => $r->item_name, 'sku' => $r->sku, 'hsn_sac' => $r->hsn_sac,
                'warehouse_id' => (int) $r->warehouse_id, 'warehouse_name' => $r->warehouse_name,
                'qty' => StockService::dec($qty), 'value' => (int) $r->value,
                'avg_unit_cost' => $qty > 0 ? round($r->value * 10000 / $qty, 2) : 0,
            ];
            $total += (int) $r->value;
        }

        return ['as_of' => $asOf, 'method' => app(InventorySettings::class)->method($companyId), 'lines' => $lines, 'total_value' => $total];
    }

    /** Current stock by age of the receipt layer it sits in (0-30, 31-60, 61-90, 90+ days). */
    public function ageing(int $companyId, ?string $asOf = null, ?int $warehouseId = null): array
    {
        $asOf = Carbon::parse($asOf ?: Carbon::today());
        $layers = DB::table('inventory_layers as l')
            ->join('inventory_items as s', 's.id', '=', 'l.inventory_item_id')
            ->join('items as i', 'i.id', '=', 's.item_id')
            ->where('l.company_id', $companyId)->where('l.qty_remaining', '>', 0)
            ->when($warehouseId, function ($q) use ($warehouseId) {
                $q->where('l.warehouse_id', $warehouseId);
            })
            ->select('l.*', 'i.name as item_name')->orderBy('i.name')->get();

        $buckets = ['0-30', '31-60', '61-90', '90+'];
        $items = [];
        $totals = array_fill_keys($buckets, ['qty' => 0, 'value' => 0]);

        foreach ($layers as $l) {
            $days = max(0, Carbon::parse($l->received_date)->diffInDays($asOf, false));
            $bucket = $days <= 30 ? '0-30' : ($days <= 60 ? '31-60' : ($days <= 90 ? '61-90' : '90+'));
            $qty = StockService::e4($l->qty_remaining);
            $initial = StockService::e4($l->qty_initial);
            $value = $initial > 0 ? (int) round($l->value_initial * $qty / $initial) : 0;

            $items[$l->inventory_item_id]['item_name'] = $l->item_name;
            $items[$l->inventory_item_id]['inventory_item_id'] = (int) $l->inventory_item_id;
            $cell = $items[$l->inventory_item_id]['buckets'][$bucket] ?? ['qty' => 0, 'value' => 0];
            $items[$l->inventory_item_id]['buckets'][$bucket] = ['qty' => $cell['qty'] + $qty, 'value' => $cell['value'] + $value];
            $totals[$bucket] = ['qty' => $totals[$bucket]['qty'] + $qty, 'value' => $totals[$bucket]['value'] + $value];
        }

        $format = function (array $cells) use ($buckets) {
            $out = [];
            foreach ($buckets as $b) {
                $out[$b] = ['qty' => StockService::dec($cells[$b]['qty'] ?? 0), 'value' => $cells[$b]['value'] ?? 0];
            }

            return $out;
        };

        return [
            'as_of' => $asOf->toDateString(),
            'buckets' => $buckets,
            'items' => array_values(array_map(function ($i) use ($format) {
                return ['inventory_item_id' => $i['inventory_item_id'], 'item_name' => $i['item_name'], 'buckets' => $format($i['buckets'])];
            }, $items)),
            'totals' => $format($totals),
        ];
    }

    /** Items whose total on-hand quantity is at or below their reorder level. */
    public function reorder(int $companyId): array
    {
        $rows = DB::table('inventory_items as s')
            ->join('items as i', 'i.id', '=', 's.item_id')
            ->leftJoin('inventory_balances as b', 'b.inventory_item_id', '=', 's.id')
            ->where('s.company_id', $companyId)->where('s.is_active', true)->where('s.reorder_level', '>', 0)
            ->groupBy('s.id', 'i.name', 's.sku', 's.reorder_level', 's.reorder_qty')
            ->selectRaw('s.id, i.name, s.sku, s.reorder_level, s.reorder_qty, COALESCE(SUM(b.qty),0) AS on_hand')
            ->orderBy('i.name')->get();

        $out = [];
        foreach ($rows as $r) {
            if (StockService::e4($r->on_hand) <= StockService::e4($r->reorder_level)) {
                $out[] = [
                    'inventory_item_id' => (int) $r->id, 'item_name' => $r->name, 'sku' => $r->sku,
                    'on_hand' => StockService::dec(StockService::e4($r->on_hand)),
                    'reorder_level' => StockService::dec(StockService::e4($r->reorder_level)),
                    'reorder_qty' => StockService::dec(StockService::e4($r->reorder_qty)),
                ];
            }
        }

        return $out;
    }
}
