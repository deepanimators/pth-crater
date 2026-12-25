<?php

namespace Modules\Inventory\Services;

use Crater\Models\Account;
use Crater\Services\Accounting\PostingService;
use Crater\Services\Audit\AuditService;
use Illuminate\Support\Facades\DB;

/**
 * Keeps stock + COGS in step with documents, idempotently (safe to call any number of times):
 *   - an invoice that is not DRAFT issues its stock-tracked lines from the default warehouse (COGS journal);
 *   - a bill that is not DRAFT receives its stock-tracked lines (inventory journal, reclassified from the bill's expense);
 *   - a DRAFT / deleted document reverses whatever it had posted.
 * If it cannot post (insufficient stock under the "block" policy, locked period) nothing is changed, the reason is
 * written to the audit log and 'blocked' is returned; the document itself is never failed by the sync.
 */
class InventoryDocumentSync
{
    protected $stock;
    protected $posting;
    protected $settings;

    public function __construct(StockService $stock, InventoryPostingService $posting, InventorySettings $settings)
    {
        $this->stock = $stock;
        $this->posting = $posting;
        $this->settings = $settings;
    }

    /** @return string posted|unchanged|removed|blocked */
    public function syncInvoice(int $id, int $companyId): string
    {
        $inv = DB::table('invoices')->where('id', $id)->where('company_id', $companyId)->first();
        $desired = [];

        if ($inv && $inv->status !== 'DRAFT') {
            $rows = DB::table('invoice_items as ii')
                ->join('inventory_items as s', function ($j) {
                    $j->on('s.item_id', '=', 'ii.item_id')->on('s.company_id', '=', 'ii.company_id');
                })
                ->where('ii.invoice_id', $id)->where('ii.company_id', $companyId)->where('s.is_active', true)->where('ii.quantity', '>', 0)
                ->select('ii.id as line_id', 's.id as stock_id', 'ii.quantity')->orderBy('ii.id')->get();
            foreach ($rows as $r) {
                $desired[(int) $r->line_id] = [(int) $r->stock_id, StockService::e4($r->quantity), (string) $inv->invoice_date];
            }
        }

        return $this->apply($companyId, 'invoice', $id, $desired, function ($lineId, $spec) use ($inv, $companyId) {
            $this->stock->issue($companyId, [
                'inventory_item_id' => $spec[0], 'qty' => StockService::dec($spec[1]) + 0, 'date' => $spec[2],
                'source_type' => 'invoice', 'source_id' => $inv->id, 'source_line_id' => $lineId,
                'reference' => 'Invoice '.$inv->invoice_number,
            ]);
        });
    }

    /** @return string posted|unchanged|removed|blocked */
    public function syncBill(int $id, int $companyId): string
    {
        $bill = DB::table('bills')->where('id', $id)->where('company_id', $companyId)->first();
        $desired = [];
        $meta = [];

        if ($bill && $bill->status !== 'DRAFT') {
            $rows = DB::table('bill_items as bi')
                ->join('inventory_items as s', function ($j) {
                    $j->on('s.item_id', '=', 'bi.item_id')->on('s.company_id', '=', 'bi.company_id');
                })
                ->leftJoin('expense_categories as ec', 'ec.id', '=', 'bi.expense_category_id')
                ->where('bi.bill_id', $id)->where('bi.company_id', $companyId)->where('s.is_active', true)->where('bi.quantity', '>', 0)
                ->select('bi.*', 's.id as stock_id', 'ec.name as category_name')->orderBy('bi.id')->get();

            // bill-level discount reduces the stock cost in proportion to each line, like the bill posting does
            $allLines = DB::table('bill_items')->where('bill_id', $id)->orderBy('id')->get();
            $weights = $allLines->map(function ($l) {
                return max(0, (int) $l->base_total);
            })->all();
            $discount = $this->allocate((int) $bill->base_discount_val, $weights);
            $discountByLine = [];
            foreach ($allLines->values() as $i => $l) {
                $discountByLine[$l->id] = $discount[$i];
            }

            foreach ($rows as $r) {
                $value = max(0, (int) $r->base_total - ($discountByLine[$r->id] ?? 0));
                $desired[(int) $r->id] = [(int) $r->stock_id, StockService::e4($r->quantity), (string) $bill->bill_date, $value];
                $meta[(int) $r->id] = $this->expenseCode($companyId, $r);
            }
        }

        return $this->apply($companyId, 'bill', $id, $desired, function ($lineId, $spec) use ($bill, $companyId, $meta) {
            $this->stock->receipt($companyId, [
                'inventory_item_id' => $spec[0], 'qty' => StockService::dec($spec[1]) + 0, 'date' => $spec[2], 'total_cost' => $spec[3],
                'source_type' => 'bill', 'source_id' => $bill->id, 'source_line_id' => $lineId,
                'counter_account_code' => $meta[$lineId], 'reference' => 'Bill '.$bill->bill_number,
            ]);
        });
    }

    protected function apply(int $companyId, string $type, int $id, array $desired, callable $post): string
    {
        $existing = DB::table('inventory_movements')->where('company_id', $companyId)->where('source_type', $type)->where('source_id', $id)
            ->where('type', '!=', 'reversal')->whereNull('reversed_at')->get();

        $signature = function (array $m) {
            ksort($m);

            return json_encode($m);
        };
        $have = [];
        foreach ($existing as $m) {
            $have[(int) $m->source_line_id] = [(int) $m->inventory_item_id, abs(StockService::e4($m->qty)), (string) $m->movement_date, abs((int) $m->value)];
        }
        $want = [];
        foreach ($desired as $line => $spec) {
            $want[$line] = [$spec[0], $spec[1], $spec[2], $type === 'bill' ? $spec[3] : ($have[$line][3] ?? 0)];
        }
        // invoice cost is decided by stock valuation, so only item / qty / date identify a line
        if ($type === 'invoice') {
            foreach ($have as $line => $spec) {
                $have[$line][3] = 0;
            }
            foreach ($want as $line => $spec) {
                $want[$line][3] = 0;
            }
        }
        if ($signature($have) === $signature($want)) {
            return 'unchanged';
        }

        try {
            DB::transaction(function () use ($companyId, $type, $id, $desired, $post) {
                $this->stock->reverseSource($companyId, $type, $id);
                foreach ($desired as $line => $spec) {
                    $post($line, $spec);
                }
                $this->posting->syncSource($companyId, $type, $id);
            }, 3);
        } catch (InventoryException $e) {
            AuditService::event('status_changed', $companyId, 'InventoryDocumentSync', $id, ucfirst($type).' #'.$id.' stock sync blocked', null, [
                'source_type' => $type, 'source_id' => $id, 'reason' => $e->getMessage(),
            ], ['blocked']);

            return 'blocked';
        }

        return $desired ? 'posted' : 'removed';
    }

    protected function expenseCode(int $companyId, object $line): string
    {
        if (! empty($line->account_id)) {
            $code = Account::where('company_id', $companyId)->where('id', $line->account_id)->where('type', 'expense')->value('code');
            if ($code) {
                return (string) $code;
            }
        }

        return app(PostingService::class)->expenseAccountCode($companyId, $line->expense_category_id ?? null, $line->category_name ?? null);
    }

    protected function allocate(int $amount, array $weights): array
    {
        $total = array_sum($weights);
        $out = [];
        $given = 0;
        $last = count($weights) - 1;
        foreach (array_values($weights) as $i => $w) {
            $out[$i] = $i === $last ? $amount - $given : ($total > 0 ? (int) round($amount * $w / $total) : 0);
            $given += $out[$i];
        }

        return $out;
    }
}
