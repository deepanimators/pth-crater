<?php

namespace Modules\Inventory\Services;

use Carbon\Carbon;
use Crater\Services\Audit\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only writer of stock tables. One call = one DB transaction (retried on deadlock); the per
 * (item, warehouse) balance row is locked FOR UPDATE (Postgres; sqlite ignores it) before anything is read,
 * so concurrent invoices / receipts serialise per stock line. Transfers lock both balances in id order.
 *
 * Quantities are handled as integers of 1/10000 unit ("e4") and money as minor-unit integers, never floats.
 * Valuation (company setting): WEIGHTED_AVG (per item+warehouse, running value/qty) or FIFO (cost layers).
 * Layers are kept in both modes so batch/ageing/reversal work the same; only the issue COST differs.
 */
class StockService
{
    protected $settings;
    protected $guard;
    protected $posting;

    public function __construct(InventorySettings $settings, PeriodGuard $guard, InventoryPostingService $posting)
    {
        $this->settings = $settings;
        $this->guard = $guard;
        $this->posting = $posting;
    }

    public static function e4($v): int
    {
        return (int) round(((float) $v) * 10000);
    }

    public static function dec(int $e4): string
    {
        return number_format($e4 / 10000, 4, '.', '');
    }

    // ------------------------------------------------------------------ public operations

    /**
     * @param array $d inventory_item_id, warehouse_id, qty, total_cost|unit_cost (minor units), date?, batch_no?, expiry_date?,
     *                 serials?, source_type?, source_id?, source_line_id?, counter_account_code?, reference?, note?, creator_id?
     */
    public function receipt(int $companyId, array $d): object
    {
        return $this->transact(function () use ($companyId, $d) {
            $item = $this->item($companyId, $d['inventory_item_id'] ?? 0);
            $wh = $this->warehouse($companyId, $d['warehouse_id'] ?? null);
            $qty = $this->positive($d['qty'] ?? 0);
            $value = $this->valueOf($d, $qty);
            $date = $this->date($d);
            $this->guard->assertOpen($companyId, $date);

            $batchId = $this->batch($companyId, $item, $d, true);
            $serials = $this->serialList($item, $d['serials'] ?? null, $qty);

            $m = $this->inbound($companyId, $item, $wh->id, $qty, $value, $date, $batchId, [[$date, $qty, $value, $batchId]], 'receipt', $d + [
                'counter_account_code' => $this->posting->counterCode($companyId, 'grni'),
            ], $serials);
            $this->serialsIn($companyId, $item, $wh->id, $serials, $m->id);

            return $this->finish($companyId, $m, $d);
        });
    }

    public function issue(int $companyId, array $d): object
    {
        return $this->transact(function () use ($companyId, $d) {
            $item = $this->item($companyId, $d['inventory_item_id'] ?? 0);
            $wh = $this->warehouse($companyId, $d['warehouse_id'] ?? null);
            $qty = $this->positive($d['qty'] ?? 0);
            $date = $this->date($d);
            $this->guard->assertOpen($companyId, $date);

            $serials = $this->serialsForIssue($companyId, $item, $wh->id, $d, $qty);
            $batchId = $this->batch($companyId, $item, $d, false);

            [$m] = $this->outbound($companyId, $item, $wh->id, $qty, $date, $batchId, 'issue', $d + [
                'counter_account_code' => $this->posting->counterCode($companyId, 'cogs'),
            ], $serials);
            $this->serialsOut($companyId, $item, $wh->id, $serials, $m->id);

            return $this->finish($companyId, $m, $d);
        });
    }

    /** Signed adjustment: qty_delta > 0 adds stock at unit_cost / total_cost (default: current average), < 0 removes it. */
    public function adjust(int $companyId, array $d): object
    {
        return $this->transact(function () use ($companyId, $d) {
            $item = $this->item($companyId, $d['inventory_item_id'] ?? 0);
            $wh = $this->warehouse($companyId, $d['warehouse_id'] ?? null);
            $delta = self::e4($d['qty_delta'] ?? 0);
            if ($delta === 0) {
                throw new InventoryException('Adjustment quantity cannot be zero.');
            }
            $date = $this->date($d);
            $this->guard->assertOpen($companyId, $date);
            $counter = $this->posting->counterCode($companyId, 'adjustment');
            $batchId = $this->batch($companyId, $item, $d, $delta > 0);

            if ($delta > 0) {
                if (! isset($d['total_cost']) && ! isset($d['unit_cost'])) {
                    $bal = DB::table('inventory_balances')->where(['company_id' => $companyId, 'inventory_item_id' => $item->id, 'warehouse_id' => $wh->id])->first();
                    $avail = $bal ? self::e4($bal->qty) : 0;
                    $d['total_cost'] = $avail > 0 ? (int) round($bal->value * $delta / $avail) : (int) round((float) $item->last_unit_cost * $delta / 10000);
                }
                $value = $this->valueOf($d, $delta);
                $serials = $this->serialList($item, $d['serials'] ?? null, $delta);
                $m = $this->inbound($companyId, $item, $wh->id, $delta, $value, $date, $batchId, [[$date, $delta, $value, $batchId]], 'adjustment', $d + ['counter_account_code' => $counter], $serials);
                $this->serialsIn($companyId, $item, $wh->id, $serials, $m->id);
            } else {
                $serials = $this->serialsForIssue($companyId, $item, $wh->id, $d, -$delta);
                [$m] = $this->outbound($companyId, $item, $wh->id, -$delta, $date, $batchId, 'adjustment', $d + ['counter_account_code' => $counter], $serials);
                $this->serialsOut($companyId, $item, $wh->id, $serials, $m->id);
            }

            return $this->finish($companyId, $m, $d);
        });
    }

    /** Move stock between warehouses at the source cost. No ledger entry (same asset account). Returns [out, in]. */
    public function transfer(int $companyId, array $d): array
    {
        return $this->transact(function () use ($companyId, $d) {
            $item = $this->item($companyId, $d['inventory_item_id'] ?? 0);
            $from = $this->warehouse($companyId, $d['from_warehouse_id'] ?? null);
            $to = $this->warehouse($companyId, $d['to_warehouse_id'] ?? null);
            if ($from->id === $to->id) {
                throw new InventoryException('Source and destination warehouse must differ.');
            }
            $qty = $this->positive($d['qty'] ?? 0);
            $date = $this->date($d);
            $this->guard->assertOpen($companyId, $date);

            $serials = $this->serialsForIssue($companyId, $item, $from->id, $d, $qty, true);
            $batchId = $this->batch($companyId, $item, $d, false);
            $ref = (string) Str::uuid();
            $meta = $d + ['transfer_ref' => $ref, 'counter_account_code' => null, 'source_type' => $d['source_type'] ?? 'manual', 'source_id' => null];

            // lock order by warehouse id (deadlock-free); outbound() locks `from`, inbound() locks `to` right after
            [$out, $uses, $shortfallValue] = $this->outbound($companyId, $item, $from->id, $qty, $date, $batchId, 'transfer_out', $meta, $serials);

            $value = -(int) $out->value;
            $layers = [];
            $usedQty = 0;
            foreach ($uses as $u) {
                $usedQty += $u['qty'];
                $layers[] = [$u['received_date'], $u['qty'], $u['value'], $u['batch_id']];
            }
            if ($uses && $this->settings->method($companyId) !== 'FIFO') {
                // weighted average: layer values are not tracked, spread the moved value by quantity
                $alloc = $this->allocate($value, array_column($uses, 'qty'));
                foreach ($layers as $i => $l) {
                    $layers[$i][2] = $alloc[$i];
                }
            }
            if ($usedQty < $qty) {                       // negative-stock shortfall leg
                $layers[] = [$date, $qty - $usedQty, $shortfallValue, $batchId];
            }
            $layerSum = array_sum(array_column($layers, 2));
            if ($layers && $layerSum !== $value) {       // keep layers == moved value
                $layers[count($layers) - 1][2] += $value - $layerSum;
            }

            $in = $this->inbound($companyId, $item, $to->id, $qty, $value, $date, $batchId, $layers ?: [[$date, $qty, $value, $batchId]], 'transfer_in', $meta, $serials);
            $this->serialsMove($companyId, $item, $to->id, $serials);

            $this->audit($companyId, 'created', $out, $item);
            $this->audit($companyId, 'created', $in, $item);

            return [$out, $in];
        });
    }

    /** Reverse one movement (or both legs of a transfer): books the opposite movement and marks the original reversed. */
    public function reverse(int $companyId, int $movementId, ?string $date = null, ?int $creatorId = null): array
    {
        return $this->transact(function () use ($companyId, $movementId, $date, $creatorId) {
            $m = DB::table('inventory_movements')->where('company_id', $companyId)->where('id', $movementId)->first();
            if (! $m) {
                throw new InventoryException('Stock movement not found.');
            }
            if ($m->type === 'reversal' || $m->reversed_at) {
                throw new InventoryException('This stock movement is already reversed or is itself a reversal.');
            }

            $legs = [$m];
            if (strpos($m->type, 'transfer_') === 0) {
                $legs = DB::table('inventory_movements')->where('company_id', $companyId)->where('transfer_ref', $m->transfer_ref)
                    ->whereNull('reversed_at')->orderByDesc('qty')->get()->all();   // inbound leg first
            }

            $done = [];
            foreach ($legs as $leg) {
                $done[] = $this->reverseOne($companyId, $leg, $date ?: Carbon::parse($leg->movement_date)->toDateString(), $creatorId);
            }

            foreach ($done as $r) {
                if ($r->source_type && $r->source_id) {
                    $this->posting->syncSource($companyId, $r->source_type, (int) $r->source_id);
                }
            }

            return $done;
        });
    }

    /** Reverse every active movement of a document (used by invoice / bill sync). */
    public function reverseSource(int $companyId, string $sourceType, int $sourceId, ?int $creatorId = null): int
    {
        $ids = DB::table('inventory_movements')->where('company_id', $companyId)
            ->where('source_type', $sourceType)->where('source_id', $sourceId)
            ->where('type', '!=', 'reversal')->whereNull('reversed_at')->orderByDesc('id')->pluck('id');

        foreach ($ids as $id) {
            $this->reverse($companyId, (int) $id, null, $creatorId);
        }

        return $ids->count();
    }

    // ------------------------------------------------------------------ core (inbound / outbound / reversal)

    /**
     * @param array $layers list of [received_date, qty_e4, value, batch_id] that make up this inbound movement
     */
    protected function inbound(int $companyId, object $item, int $warehouseId, int $qty, int $value, string $date, ?int $batchId, array $layers, string $type, array $meta, ?array $serials): object
    {
        $bal = $this->lockBalance($companyId, $item->id, $warehouseId);
        $balQty = self::e4($bal->qty);
        $deficit = max(0, -$balQty);                         // negative stock already booked: new stock covers it first
        $now = now();

        $movementId = $this->insertMovement($companyId, $item->id, $warehouseId, $type, $qty, $value, $date, $batchId, $serials, $meta, $balQty + $qty, (int) $bal->value + $value);

        foreach ($layers as [$layerDate, $lq, $lv, $lb]) {
            $off = min($deficit, $lq);
            $deficit -= $off;
            $net = $lq - $off;
            $netValue = $lq > 0 ? (int) round($lv * $net / $lq) : 0;
            DB::table('inventory_layers')->insert([
                'company_id' => $companyId, 'inventory_item_id' => $item->id, 'warehouse_id' => $warehouseId, 'batch_id' => $lb,
                'movement_id' => $movementId, 'received_date' => $layerDate,
                'qty_initial' => self::dec($net), 'qty_remaining' => self::dec($net),
                'value_initial' => $netValue, 'value_remaining' => $netValue,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        DB::table('inventory_balances')->where('id', $bal->id)->update([
            'qty' => self::dec($balQty + $qty), 'value' => (int) $bal->value + $value, 'updated_at' => $now,
        ]);

        if ($type === 'receipt' && $qty > 0 || ($type === 'adjustment' && $qty > 0)) {
            DB::table('inventory_items')->where('id', $item->id)->update(['last_unit_cost' => round($value * 10000 / $qty, 4)]);
        }

        return DB::table('inventory_movements')->where('id', $movementId)->first();
    }

    /**
     * @return array{0:object,1:array,2:int} movement row, layer uses, shortfall value
     */
    protected function outbound(int $companyId, object $item, int $warehouseId, int $qty, string $date, ?int $batchId, string $type, array $meta, ?array $serials): array
    {
        $bal = $this->lockBalance($companyId, $item->id, $warehouseId);
        $avail = self::e4($bal->qty);
        $fifo = $this->settings->method($companyId) === 'FIFO';

        if ($qty > $avail && ! $this->settings->allowNegative($companyId)) {
            $name = DB::table('items')->where('id', $item->item_id)->value('name') ?: ('#'.$item->id);
            throw new InventoryException("Insufficient stock for {$name}: need ".rtrim(rtrim(self::dec($qty), '0'), '.').', available '.rtrim(rtrim(self::dec(max(0, $avail)), '0'), '.').'.');
        }

        $layers = DB::table('inventory_layers as l')
            ->leftJoin('inventory_batches as b', 'b.id', '=', 'l.batch_id')
            ->where('l.company_id', $companyId)->where('l.inventory_item_id', $item->id)->where('l.warehouse_id', $warehouseId)
            ->where('l.qty_remaining', '>', 0)
            ->when($batchId, function ($q) use ($batchId) {
                $q->where('l.batch_id', $batchId);
            })
            ->orderByRaw('CASE WHEN b.expiry_date IS NULL THEN 1 ELSE 0 END')->orderBy('b.expiry_date')
            ->orderBy('l.received_date')->orderBy('l.id')
            ->select('l.*')->get();

        $need = $qty;
        $uses = [];
        $layerValue = 0;
        $now = now();
        foreach ($layers as $layer) {
            if ($need <= 0) {
                break;
            }
            $remaining = self::e4($layer->qty_remaining);
            $take = min($need, $remaining);
            $val = $fifo ? ($take === $remaining ? (int) $layer->value_remaining : (int) round($layer->value_remaining * $take / $remaining)) : 0;
            DB::table('inventory_layers')->where('id', $layer->id)->update([
                'qty_remaining' => self::dec($remaining - $take),
                'value_remaining' => $fifo ? (int) $layer->value_remaining - $val : (int) $layer->value_remaining,
                'updated_at' => $now,
            ]);
            $uses[] = ['layer_id' => $layer->id, 'qty' => $take, 'value' => $val, 'received_date' => (string) $layer->received_date, 'batch_id' => $layer->batch_id];
            $layerValue += $val;
            $need -= $take;
        }

        $shortfall = $need;
        if ($shortfall > 0 && $batchId && $avail >= $qty) {
            throw new InventoryException('The selected batch does not hold enough stock.');
        }
        $shortfallValue = $shortfall > 0 ? (int) round((float) $item->last_unit_cost * $shortfall / 10000) : 0;

        if ($fifo) {
            $value = $layerValue + $shortfallValue;
        } else {
            $covered = $qty - $shortfall;
            $wa = $avail > 0 && $covered > 0 ? ($covered >= $avail ? (int) $bal->value : (int) round($bal->value * $covered / $avail)) : 0;
            $value = $wa + $shortfallValue;
        }

        $movementId = $this->insertMovement($companyId, $item->id, $warehouseId, $type, -$qty, -$value, $date, $batchId, $serials, $meta, $avail - $qty, (int) $bal->value - $value);

        foreach ($uses as $u) {
            DB::table('inventory_layer_uses')->insert([
                'company_id' => $companyId, 'movement_id' => $movementId, 'layer_id' => $u['layer_id'], 'qty' => self::dec($u['qty']), 'value' => $u['value'],
            ]);
        }

        DB::table('inventory_balances')->where('id', $bal->id)->update([
            'qty' => self::dec($avail - $qty), 'value' => (int) $bal->value - $value, 'updated_at' => $now,
        ]);

        return [DB::table('inventory_movements')->where('id', $movementId)->first(), $uses, $shortfallValue];
    }

    protected function reverseOne(int $companyId, object $m, string $date, ?int $creatorId): object
    {
        $this->guard->assertOpen($companyId, $m->movement_date);
        $this->guard->assertOpen($companyId, $date);

        $bal = $this->lockBalance($companyId, $m->inventory_item_id, $m->warehouse_id);
        $qty = self::e4($m->qty);
        $value = (int) $m->value;
        $now = now();

        if ($qty > 0) {
            $layers = DB::table('inventory_layers')->where('movement_id', $m->id)->get();
            foreach ($layers as $l) {
                if (self::e4($l->qty_remaining) !== self::e4($l->qty_initial)) {
                    throw new InventoryException('Stock from this receipt has already been used and cannot be reversed; post an adjustment instead.');
                }
            }
            DB::table('inventory_layers')->where('movement_id', $m->id)->update(['qty_remaining' => 0, 'value_remaining' => 0, 'updated_at' => $now]);
        } else {
            foreach (DB::table('inventory_layer_uses')->where('movement_id', $m->id)->get() as $use) {
                DB::table('inventory_layers')->where('id', $use->layer_id)->update([
                    'qty_remaining' => DB::raw('qty_remaining + '.(float) $use->qty),
                    'value_remaining' => DB::raw('value_remaining + '.(int) $use->value),
                    'updated_at' => $now,
                ]);
            }
        }

        $newQty = self::e4($bal->qty) - $qty;
        $newValue = (int) $bal->value - $value;

        $this->reverseSerials($companyId, $m);

        $id = $this->insertMovement($companyId, $m->inventory_item_id, $m->warehouse_id, 'reversal', -$qty, -$value, $date, $m->batch_id, null, [
            'source_type' => $m->source_type, 'source_id' => $m->source_id, 'source_line_id' => $m->source_line_id,
            'transfer_ref' => $m->transfer_ref, 'counter_account_code' => $m->counter_account_code,
            'reference' => 'Reversal of #'.$m->id, 'creator_id' => $creatorId,
        ], $newQty, $newValue, $m->id);

        DB::table('inventory_balances')->where('id', $bal->id)->update(['qty' => self::dec($newQty), 'value' => $newValue, 'updated_at' => $now]);
        DB::table('inventory_movements')->where('id', $m->id)->update(['reversed_at' => $now, 'updated_at' => $now]);

        $row = DB::table('inventory_movements')->where('id', $id)->first();
        AuditService::event('reverse', $companyId, 'InventoryMovement', $m->id, 'Stock movement #'.$m->id, null, ['reversal_movement_id' => $id, 'date' => $date], ['reversed_at']);

        return $row;
    }

    // ------------------------------------------------------------------ helpers

    protected function transact(callable $callback)
    {
        return DB::transaction($callback, 3);
    }

    protected function item(int $companyId, $id): object
    {
        $row = DB::table('inventory_items')->where('company_id', $companyId)->where('id', (int) $id)->first();
        if (! $row || ! $row->is_active) {
            throw new InventoryException('Stock item not found or inactive.');
        }

        return $row;
    }

    protected function warehouse(int $companyId, $id): object
    {
        if (! $id) {
            $id = $this->defaultWarehouseId($companyId);
        }
        $row = DB::table('inventory_warehouses')->where('company_id', $companyId)->where('id', (int) $id)->first();
        if (! $row || ! $row->is_active) {
            throw new InventoryException('Warehouse not found or inactive.');
        }

        return $row;
    }

    /** Company's default warehouse (setting, else flagged, else first); a "Main" warehouse is created on first need. */
    public function defaultWarehouseId(int $companyId): int
    {
        $id = $this->settings->get($companyId, 'inventory_default_warehouse_id');
        if ($id && DB::table('inventory_warehouses')->where('company_id', $companyId)->where('id', $id)->where('is_active', true)->exists()) {
            return (int) $id;
        }
        $row = DB::table('inventory_warehouses')->where('company_id', $companyId)->where('is_active', true)->orderByDesc('is_default')->orderBy('id')->first();
        if ($row) {
            return (int) $row->id;
        }

        return (int) DB::table('inventory_warehouses')->insertGetId([
            'company_id' => $companyId, 'name' => 'Main', 'code' => 'MAIN', 'is_default' => true, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function lockBalance(int $companyId, int $itemId, int $warehouseId): object
    {
        $key = ['company_id' => $companyId, 'inventory_item_id' => $itemId, 'warehouse_id' => $warehouseId];
        DB::table('inventory_balances')->insertOrIgnore($key + ['qty' => 0, 'value' => 0, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('inventory_balances')->where($key)->lockForUpdate()->first();
    }

    protected function positive($qty): int
    {
        $e4 = self::e4($qty);
        if ($e4 <= 0) {
            throw new InventoryException('Quantity must be greater than zero.');
        }

        return $e4;
    }

    protected function valueOf(array $d, int $qtyE4): int
    {
        if (isset($d['total_cost'])) {
            $value = (int) round((float) $d['total_cost']);
        } elseif (isset($d['unit_cost'])) {
            $value = (int) round((float) $d['unit_cost'] * $qtyE4 / 10000);
        } else {
            throw new InventoryException('A unit cost or total cost is required.');
        }
        if ($value < 0) {
            throw new InventoryException('Cost cannot be negative.');
        }

        return $value;
    }

    protected function date(array $d): string
    {
        return Carbon::parse($d['date'] ?? now())->toDateString();
    }

    protected function batch(int $companyId, object $item, array $d, bool $create): ?int
    {
        if (! $item->track_batches) {
            return null;
        }
        $no = trim((string) ($d['batch_no'] ?? ''));
        if ($no === '') {
            if ($create) {
                throw new InventoryException('This item is batch tracked: a batch number is required.');
            }

            return null;
        }
        $row = DB::table('inventory_batches')->where(['company_id' => $companyId, 'inventory_item_id' => $item->id, 'batch_no' => $no])->first();
        if ($row) {
            return (int) $row->id;
        }
        if (! $create) {
            throw new InventoryException("Batch {$no} does not exist.");
        }

        return (int) DB::table('inventory_batches')->insertGetId([
            'company_id' => $companyId, 'inventory_item_id' => $item->id, 'batch_no' => $no,
            'expiry_date' => ! empty($d['expiry_date']) ? Carbon::parse($d['expiry_date'])->toDateString() : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function serialList(object $item, $serials, int $qtyE4): ?array
    {
        if (! $item->track_serials) {
            return null;
        }
        $list = array_values(array_unique(array_filter(array_map('trim', array_map('strval', (array) $serials)), 'strlen')));
        if ($qtyE4 % 10000 !== 0 || count($list) !== intdiv($qtyE4, 10000)) {
            throw new InventoryException('This item is serial tracked: supply exactly one distinct serial number per unit.');
        }

        return $list;
    }

    protected function serialsForIssue(int $companyId, object $item, int $warehouseId, array $d, int $qtyE4, bool $move = false): ?array
    {
        if (! $item->track_serials) {
            return null;
        }
        if (empty($d['serials'])) {                     // automatic pick (oldest in stock first), e.g. for invoice sync
            if ($qtyE4 % 10000 !== 0) {
                throw new InventoryException('Serial tracked items must be issued in whole units.');
            }
            $d['serials'] = DB::table('inventory_serials')->where(['company_id' => $companyId, 'inventory_item_id' => $item->id, 'warehouse_id' => $warehouseId, 'status' => 'in_stock'])
                ->orderBy('id')->limit(intdiv($qtyE4, 10000))->pluck('serial_no')->all();
        }

        return $this->serialList($item, $d['serials'], $qtyE4);
    }

    protected function serialsIn(int $companyId, object $item, int $warehouseId, ?array $serials, int $movementId): void
    {
        foreach ($serials ?? [] as $no) {
            $key = ['company_id' => $companyId, 'inventory_item_id' => $item->id, 'serial_no' => $no];
            $row = DB::table('inventory_serials')->where($key)->first();
            if ($row && $row->status === 'in_stock') {
                throw new InventoryException("Serial {$no} is already in stock.");
            }
            $values = ['warehouse_id' => $warehouseId, 'status' => 'in_stock', 'receipt_movement_id' => $movementId, 'issue_movement_id' => null, 'updated_at' => now()];
            if ($row) {
                DB::table('inventory_serials')->where('id', $row->id)->update($values);
            } else {
                DB::table('inventory_serials')->insert($key + $values + ['created_at' => now()]);
            }
        }
    }

    protected function serialsOut(int $companyId, object $item, int $warehouseId, ?array $serials, int $movementId): void
    {
        foreach ($serials ?? [] as $no) {
            $n = DB::table('inventory_serials')->where(['company_id' => $companyId, 'inventory_item_id' => $item->id, 'serial_no' => $no, 'warehouse_id' => $warehouseId, 'status' => 'in_stock'])
                ->update(['status' => 'issued', 'issue_movement_id' => $movementId, 'updated_at' => now()]);
            if ($n !== 1) {
                throw new InventoryException("Serial {$no} is not in stock in this warehouse.");
            }
        }
    }

    protected function serialsMove(int $companyId, object $item, int $toWarehouseId, ?array $serials): void
    {
        foreach ($serials ?? [] as $no) {
            DB::table('inventory_serials')->where(['company_id' => $companyId, 'inventory_item_id' => $item->id, 'serial_no' => $no])
                ->update(['warehouse_id' => $toWarehouseId, 'updated_at' => now()]);
        }
    }

    protected function reverseSerials(int $companyId, object $m): void
    {
        $serials = $m->serials ? json_decode($m->serials, true) : [];
        if (! $serials) {
            return;
        }
        $where = ['company_id' => $companyId, 'inventory_item_id' => $m->inventory_item_id];

        if ($m->type === 'transfer_in') {
            $from = DB::table('inventory_movements')->where('transfer_ref', $m->transfer_ref)->where('type', 'transfer_out')->value('warehouse_id');
            DB::table('inventory_serials')->where($where)->whereIn('serial_no', $serials)->update(['warehouse_id' => $from, 'updated_at' => now()]);
        } elseif ($m->type === 'transfer_out') {
            return;                                     // already moved back with the inbound leg
        } elseif (self::e4($m->qty) > 0) {
            DB::table('inventory_serials')->where($where)->whereIn('serial_no', $serials)->where('status', 'in_stock')->delete();
        } else {
            DB::table('inventory_serials')->where($where)->whereIn('serial_no', $serials)
                ->update(['status' => 'in_stock', 'warehouse_id' => $m->warehouse_id, 'issue_movement_id' => null, 'updated_at' => now()]);
        }
    }

    protected function insertMovement(int $companyId, int $itemId, int $warehouseId, string $type, int $qty, int $value, string $date, ?int $batchId, ?array $serials, array $meta, int $qtyAfter, int $valueAfter, ?int $reversalOf = null): int
    {
        return (int) DB::table('inventory_movements')->insertGetId([
            'company_id' => $companyId, 'inventory_item_id' => $itemId, 'warehouse_id' => $warehouseId, 'type' => $type,
            'qty' => self::dec($qty), 'value' => $value, 'movement_date' => $date, 'batch_id' => $batchId,
            'serials' => $serials ? json_encode($serials) : null,
            'source_type' => $meta['source_type'] ?? 'manual', 'source_id' => $meta['source_id'] ?? null, 'source_line_id' => $meta['source_line_id'] ?? null,
            'transfer_ref' => $meta['transfer_ref'] ?? null, 'counter_account_code' => $meta['counter_account_code'] ?? null,
            'reversal_of' => $reversalOf, 'reference' => isset($meta['reference']) ? Str::limit((string) $meta['reference'], 250, '') : null,
            'note' => $meta['note'] ?? null, 'creator_id' => $meta['creator_id'] ?? null,
            'qty_after' => self::dec($qtyAfter), 'value_after' => $valueAfter,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Manual movements own their ledger entry (source = the movement itself); document movements are posted by the document sync. */
    protected function finish(int $companyId, object $m, array $d): object
    {
        if ($m->source_type === 'manual' && ! $m->source_id) {
            DB::table('inventory_movements')->where('id', $m->id)->update(['source_id' => $m->id]);
            $m->source_id = $m->id;
        }
        if ($m->counter_account_code && $m->source_type === 'manual') {
            $this->posting->syncSource($companyId, 'manual', (int) $m->id);
        }
        $this->audit($companyId, 'created', $m, null);

        return $m;
    }

    protected function audit(int $companyId, string $event, object $m, ?object $item): void
    {
        AuditService::event($event, $companyId, 'InventoryMovement', $m->id, ucfirst($m->type).' #'.$m->id, null, [
            'inventory_item_id' => $m->inventory_item_id, 'warehouse_id' => $m->warehouse_id, 'type' => $m->type,
            'qty' => $m->qty, 'value' => $m->value, 'movement_date' => (string) $m->movement_date,
            'source_type' => $m->source_type, 'source_id' => $m->source_id,
        ]);
    }

    /** Split $amount over integer weights, remainder to the last (sums exactly to $amount). */
    protected function allocate(int $amount, array $weights): array
    {
        $total = array_sum($weights);
        $out = [];
        $given = 0;
        foreach ($weights as $i => $w) {
            $out[$i] = $i === array_key_last($weights) ? $amount - $given : (int) round($amount * $w / max(1, $total));
            $given += $out[$i];
        }

        return $out;
    }
}
