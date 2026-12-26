<?php

namespace Modules\Inventory\Http;

use Crater\Http\Controllers\Controller;
use Crater\Services\Audit\AuditService;
use Crater\Support\Rbac\Rbac;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Services\InventoryDocumentSync;
use Modules\Inventory\Services\InventoryException;
use Modules\Inventory\Services\InventoryReportService;
use Modules\Inventory\Services\InventorySettings;
use Modules\Inventory\Services\StockService;

/**
 * Inventory API (prefix /api/v1/inventory, middleware module:inventory). Company comes from the `company` header,
 * which the `company` middleware has already checked against the user's memberships. Access needs the company owner or
 * the `<action>-inventory` ability (view, create, edit, approve). Business-rule failures answer 422 with {message}.
 */
class InventoryController extends Controller
{
    protected function company(Request $request): int
    {
        return (int) $request->header('company');
    }

    /** RBAC `inventory` (config/rbac.php): view for reads, create/edit/approve (reverse) for writes; the owner always passes. */
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            Rbac::authorize($request->user(), 'inventory', Rbac::actionFor($request));

            return $next($request);
        });
    }

    protected function authorizeWrite(Request $request): void
    {
        Rbac::authorize($request->user(), 'inventory', Rbac::actionFor($request));
    }

    protected function guard(callable $callback): JsonResponse
    {
        try {
            return response()->json($callback());
        } catch (InventoryException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    // ---------------------------------------------------------------- warehouses

    public function warehouses(Request $request)
    {
        return response()->json(['data' => DB::table('inventory_warehouses')->where('company_id', $this->company($request))->orderBy('name')->get()]);
    }

    public function storeWarehouse(Request $request)
    {
        $this->authorizeWrite($request);
        $c = $this->company($request);
        $data = $request->validate(['name' => 'required|string|max:120', 'code' => 'nullable|string|max:20', 'address' => 'nullable|string|max:500', 'is_default' => 'boolean']);

        if (DB::table('inventory_warehouses')->where('company_id', $c)->where('name', $data['name'])->exists()) {
            return response()->json(['message' => 'A warehouse with this name already exists.'], 422);
        }
        $id = DB::table('inventory_warehouses')->insertGetId($data + ['company_id' => $c, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        if (! empty($data['is_default'])) {
            DB::table('inventory_warehouses')->where('company_id', $c)->where('id', '!=', $id)->update(['is_default' => false]);
        }
        AuditService::event('created', $c, 'InventoryWarehouse', $id, $data['name'], null, $data);

        return response()->json(['data' => DB::table('inventory_warehouses')->find($id)], 201);
    }

    public function updateWarehouse(Request $request, int $id)
    {
        $this->authorizeWrite($request);
        $c = $this->company($request);
        $row = DB::table('inventory_warehouses')->where('company_id', $c)->where('id', $id)->first();
        abort_unless($row, 404);
        $data = $request->validate(['name' => 'sometimes|string|max:120', 'code' => 'nullable|string|max:20', 'address' => 'nullable|string|max:500', 'is_default' => 'boolean', 'is_active' => 'boolean']);

        DB::table('inventory_warehouses')->where('id', $id)->update($data + ['updated_at' => now()]);
        if (! empty($data['is_default'])) {
            DB::table('inventory_warehouses')->where('company_id', $c)->where('id', '!=', $id)->update(['is_default' => false]);
        }
        AuditService::event('updated', $c, 'InventoryWarehouse', $id, $row->name, (array) $row, $data, array_keys($data));

        return response()->json(['data' => DB::table('inventory_warehouses')->find($id)]);
    }

    // ---------------------------------------------------------------- stock items

    public function items(Request $request)
    {
        $c = $this->company($request);
        $rows = DB::table('inventory_items as s')
            ->join('items as i', 'i.id', '=', 's.item_id')
            ->leftJoin('inventory_balances as b', 'b.inventory_item_id', '=', 's.id')
            ->where('s.company_id', $c)
            ->when($request->query('search'), function ($q, $term) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($term)).'%';
                $q->where(function ($w) use ($like) {
                    $w->whereRaw('LOWER(i.name) LIKE ?', [$like])->orWhereRaw('LOWER(s.sku) LIKE ?', [$like]);
                });
            })
            ->groupBy('s.id', 'i.name', 'i.hsn_sac', 'i.gst_rate')
            ->selectRaw('s.*, i.name AS item_name, i.hsn_sac, i.gst_rate, COALESCE(SUM(b.qty),0) AS on_hand, COALESCE(SUM(b.value),0) AS stock_value')
            ->orderBy('i.name')->limit(500)->get();

        return response()->json(['data' => $rows]);
    }

    public function storeItem(Request $request)
    {
        $this->authorizeWrite($request);
        $c = $this->company($request);
        $data = $request->validate([
            'item_id' => 'required|integer', 'sku' => 'nullable|string|max:60', 'track_batches' => 'boolean', 'track_serials' => 'boolean',
            'reorder_level' => 'nullable|numeric|min:0', 'reorder_qty' => 'nullable|numeric|min:0', 'hsn_sac' => 'nullable|string|max:10',
        ]);

        $item = DB::table('items')->where('company_id', $c)->where('id', $data['item_id'])->first();
        if (! $item) {
            return response()->json(['message' => 'Item not found.'], 422);
        }
        if (DB::table('inventory_items')->where('company_id', $c)->where('item_id', $item->id)->exists()) {
            return response()->json(['message' => 'This item is already tracked in inventory.'], 422);
        }
        if (isset($data['hsn_sac'])) {
            DB::table('items')->where('id', $item->id)->update(['hsn_sac' => $data['hsn_sac']]);
        }
        unset($data['hsn_sac']);

        $id = DB::table('inventory_items')->insertGetId($data + ['company_id' => $c, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        AuditService::event('created', $c, 'InventoryItem', $id, $item->name, null, $data);

        return response()->json(['data' => DB::table('inventory_items')->find($id)], 201);
    }

    public function updateItem(Request $request, int $id)
    {
        $this->authorizeWrite($request);
        $c = $this->company($request);
        $row = DB::table('inventory_items')->where('company_id', $c)->where('id', $id)->first();
        abort_unless($row, 404);
        $data = $request->validate([
            'sku' => 'nullable|string|max:60', 'reorder_level' => 'nullable|numeric|min:0', 'reorder_qty' => 'nullable|numeric|min:0',
            'is_active' => 'boolean', 'hsn_sac' => 'nullable|string|max:10',
        ]);
        if (array_key_exists('hsn_sac', $data)) {
            DB::table('items')->where('company_id', $c)->where('id', $row->item_id)->update(['hsn_sac' => $data['hsn_sac']]);
            unset($data['hsn_sac']);
        }
        if ($data) {
            DB::table('inventory_items')->where('id', $id)->update($data + ['updated_at' => now()]);
            AuditService::event('updated', $c, 'InventoryItem', $id, 'Stock item #'.$id, (array) $row, $data, array_keys($data));
        }

        return response()->json(['data' => DB::table('inventory_items')->find($id)]);
    }

    // ---------------------------------------------------------------- movements

    public function movements(Request $request)
    {
        $c = $this->company($request);
        $rows = DB::table('inventory_movements')->where('company_id', $c)
            ->when($request->query('inventory_item_id'), function ($q, $v) {
                $q->where('inventory_item_id', (int) $v);
            })
            ->when($request->query('warehouse_id'), function ($q, $v) {
                $q->where('warehouse_id', (int) $v);
            })
            ->orderByDesc('id')->limit(200)->get();

        return response()->json(['data' => $rows]);
    }

    public function receipt(Request $request, StockService $stock)
    {
        return $this->movement($request, function ($c, $d) use ($stock) {
            return $stock->receipt($c, $d);
        }, ['total_cost' => 'nullable|integer|min:0', 'unit_cost' => 'nullable|numeric|min:0', 'batch_no' => 'nullable|string|max:60', 'expiry_date' => 'nullable|date', 'serials' => 'nullable|array|max:500', 'serials.*' => 'string|max:80', 'qty' => 'required|numeric|gt:0', 'warehouse_id' => 'nullable|integer']);
    }

    public function issue(Request $request, StockService $stock)
    {
        return $this->movement($request, function ($c, $d) use ($stock) {
            return $stock->issue($c, $d);
        }, ['batch_no' => 'nullable|string|max:60', 'serials' => 'nullable|array|max:500', 'serials.*' => 'string|max:80', 'qty' => 'required|numeric|gt:0', 'warehouse_id' => 'nullable|integer']);
    }

    public function adjust(Request $request, StockService $stock)
    {
        return $this->movement($request, function ($c, $d) use ($stock) {
            return $stock->adjust($c, $d);
        }, ['qty_delta' => 'required|numeric', 'total_cost' => 'nullable|integer|min:0', 'unit_cost' => 'nullable|numeric|min:0', 'batch_no' => 'nullable|string|max:60', 'expiry_date' => 'nullable|date', 'serials' => 'nullable|array|max:500', 'serials.*' => 'string|max:80', 'warehouse_id' => 'nullable|integer']);
    }

    public function transfer(Request $request, StockService $stock)
    {
        $this->authorizeWrite($request);

        return $this->guard(function () use ($request, $stock) {
            $d = $request->validate(['inventory_item_id' => 'required|integer', 'from_warehouse_id' => 'required|integer', 'to_warehouse_id' => 'required|integer',
                'qty' => 'required|numeric|gt:0', 'date' => 'nullable|date', 'batch_no' => 'nullable|string|max:60', 'serials' => 'nullable|array|max:500', 'serials.*' => 'string|max:80',
                'reference' => 'nullable|string|max:250', 'note' => 'nullable|string|max:1000']);
            [$out, $in] = $stock->transfer($this->company($request), $d + ['creator_id' => $request->user()->id]);

            return ['data' => ['out' => $out, 'in' => $in]];
        });
    }

    public function reverse(Request $request, StockService $stock, int $id)
    {
        $this->authorizeWrite($request);

        return $this->guard(function () use ($request, $stock, $id) {
            $d = $request->validate(['date' => 'nullable|date']);

            return ['data' => $stock->reverse($this->company($request), $id, $d['date'] ?? null, $request->user()->id)];
        });
    }

    protected function movement(Request $request, callable $do, array $rules)
    {
        $this->authorizeWrite($request);

        return $this->guard(function () use ($request, $do, $rules) {
            $d = $request->validate($rules + ['inventory_item_id' => 'required|integer', 'date' => 'nullable|date', 'reference' => 'nullable|string|max:250', 'note' => 'nullable|string|max:1000']);
            // never let a client pick the ledger side or link a movement to a document
            $m = $do($this->company($request), $d + ['creator_id' => $request->user()->id]);

            return ['data' => $m];
        });
    }

    // ---------------------------------------------------------------- reports

    public function ledger(Request $request, InventoryReportService $reports)
    {
        $d = $request->validate(['inventory_item_id' => 'required|integer', 'warehouse_id' => 'nullable|integer', 'from' => 'nullable|date', 'to' => 'nullable|date']);

        return response()->json($reports->ledger($this->company($request), (int) $d['inventory_item_id'], $d['warehouse_id'] ?? null, $d['from'] ?? null, $d['to'] ?? null));
    }

    public function valuation(Request $request, InventoryReportService $reports)
    {
        $d = $request->validate(['as_of' => 'nullable|date', 'warehouse_id' => 'nullable|integer']);

        return response()->json($reports->valuation($this->company($request), $d['as_of'] ?? null, $d['warehouse_id'] ?? null));
    }

    public function ageing(Request $request, InventoryReportService $reports)
    {
        $d = $request->validate(['as_of' => 'nullable|date', 'warehouse_id' => 'nullable|integer']);

        return response()->json($reports->ageing($this->company($request), $d['as_of'] ?? null, $d['warehouse_id'] ?? null));
    }

    public function reorder(Request $request, InventoryReportService $reports)
    {
        return response()->json(['data' => $reports->reorder($this->company($request))]);
    }

    // ---------------------------------------------------------------- settings / document sync

    public function settings(Request $request, InventorySettings $settings)
    {
        return response()->json(['data' => $settings->all($this->company($request))]);
    }

    public function updateSettings(Request $request, InventorySettings $settings)
    {
        $this->authorizeWrite($request);
        $c = $this->company($request);

        return $this->guard(function () use ($request, $settings, $c) {
            $old = $settings->all($c);
            $new = $settings->update($c, $request->only(array_keys(InventorySettings::DEFAULTS)));
            AuditService::event('updated', $c, 'InventorySettings', $c, 'Inventory settings', $old, $new, array_keys($new));

            return ['data' => $settings->all($c)];
        });
    }

    /** Re-run the stock/COGS sync of one invoice or bill (e.g. after stock was added for a previously blocked document). */
    public function resync(Request $request, InventoryDocumentSync $sync)
    {
        $this->authorizeWrite($request);
        $d = $request->validate(['type' => 'required|in:invoice,bill', 'id' => 'required|integer']);
        $c = $this->company($request);

        return $this->guard(function () use ($sync, $d, $c) {
            return ['result' => $d['type'] === 'invoice' ? $sync->syncInvoice((int) $d['id'], $c) : $sync->syncBill((int) $d['id'], $c)];
        });
    }
}
