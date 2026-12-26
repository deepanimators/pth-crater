<?php

namespace Crater\Services\Accounting;

use Crater\Models\Account;
use Illuminate\Support\Facades\DB;

/**
 * Posts purchase documents to the general ledger (accrual, Indian GST). One journal per source
 * document, replaced idempotently. Amounts are minor units in the company base currency.
 *
 * Bill (status != DRAFT): Dr expense account(s) (net of discount, + non-creditable tax)
 *                         Dr 1300 Input GST (eligible tax, one line per tax name)
 *                         Cr 2100 Accounts Payable (bill total)
 * Bill payment:           Dr 2100 Accounts Payable | Cr bank / cash (account chosen or by payment method)
 * Vendor opening balance: Dr 3900 Opening Balance Equity | Cr 2100 Accounts Payable
 */
class PurchasePostingService
{
    public const SOURCE_BILL = 'bill';
    public const SOURCE_BILL_PAYMENT = 'bill_payment';
    public const SOURCE_VENDOR_OPENING = 'vendor_opening';

    public function enabled(int $companyId): bool
    {
        return app(PostingService::class)->enabled($companyId);
    }

    // ---------------------------------------------------------------- builders (pure)

    /**
     * @param object $bill   bills row
     * @param \Illuminate\Support\Collection $items bill_items rows (with expense category name as category_name)
     * @param \Illuminate\Support\Collection $taxes bill_taxes rows
     * @return array{entry:?array,notes:array}
     */
    public function buildBillEntry(object $bill, $items, $taxes): array
    {
        $notes = [];
        $companyId = (int) $bill->company_id;
        $rate = $this->rate($bill);
        $total = $this->money($bill->total, $rate);

        if ($total <= 0 || $items->isEmpty()) {
            return ['entry' => null, 'notes' => ['zero total or no items']];
        }

        $posting = app(PostingService::class);
        $subTotal = max(1, (int) $bill->sub_total);

        // bill-level discount spread over items by their net value
        $discountShare = $this->allocate((int) $bill->discount_val, $items->pluck('total')->map(function ($v) {
            return max(0, (int) $v);
        })->all());

        $ineligibleBill = collect($taxes)->whereNull('bill_item_id')->filter(function ($t) {
            return ! $this->truthy($t->itc_eligible);
        })->sum('amount');
        $ineligibleBillShare = $this->allocate((int) $ineligibleBill, $items->pluck('total')->map(function ($v) {
            return max(0, (int) $v);
        })->all());

        $expense = [];  // account code => minor units (document currency)
        foreach ($items->values() as $i => $item) {
            $code = $this->expenseCode($companyId, $item, $posting);
            $itemIneligible = collect($taxes)->where('bill_item_id', $item->id)->filter(function ($t) {
                return ! $this->truthy($t->itc_eligible);
            })->sum('amount');
            $cost = (int) $item->total - $discountShare[$i] + (int) $itemIneligible + $ineligibleBillShare[$i];
            $expense[$code] = ($expense[$code] ?? 0) + $cost;
        }

        $inputTax = [];  // tax name => amount (eligible only)
        foreach ($taxes as $tax) {
            if ($this->truthy($tax->itc_eligible) && (int) $tax->amount !== 0) {
                $inputTax[$tax->name] = ($inputTax[$tax->name] ?? 0) + (int) $tax->amount;
            }
        }

        $vendor = (string) ($bill->vendor_name ?? '');
        $lines = [];

        foreach ($expense as $code => $amount) {
            if ($amount === 0) {
                continue;
            }
            $m = $this->money($amount, $rate);
            $lines[] = ['account_code' => (string) $code, 'debit' => max($m, 0), 'credit' => max(-$m, 0), 'memo' => 'Bill '.$bill->bill_number];
        }

        foreach ($inputTax as $name => $amount) {
            $m = $this->money($amount, $rate);
            $lines[] = ['account_code' => '1300', 'debit' => max($m, 0), 'credit' => max(-$m, 0), 'memo' => 'Input '.$name];
        }

        $lines[] = [
            'account_code' => '2100',
            'debit' => 0,
            'credit' => $total,
            'memo' => 'Bill '.$bill->bill_number.($vendor !== '' ? ' - '.$vendor : '').(! empty($bill->vendor_bill_number) ? ' (ref '.$bill->vendor_bill_number.')' : ''),
        ];

        foreach ($inputTax as $name => $_) {
            if (stripos($name, 'gst') === false && stripos($name, 'vat') === false) {
                $notes[] = 'tax "'.$name.'" treated as input tax credit';
            }
        }

        return ['entry' => [
            'date' => (string) $bill->bill_date,
            'memo' => 'Bill '.$bill->bill_number.($vendor !== '' ? ' - '.$vendor : ''),
            'lines' => $lines,
            // a few paise of rounding when a foreign-currency bill is converted line by line
            'rounding_tolerance' => max(100, $items->count() * 5 + count($inputTax) * 5),
        ], 'notes' => $notes];
    }

    public function buildBillPaymentEntry(object $payment): ?array
    {
        $rate = $this->rate($payment);
        $amount = $this->money($payment->amount, $rate);

        if ($amount <= 0) {
            return null;
        }

        $posting = app(PostingService::class);
        $creditCode = null;

        if (! empty($payment->account_id)) {
            $creditCode = Account::where('company_id', $payment->company_id)->where('id', $payment->account_id)->where('is_active', true)->value('code');
        }
        $creditCode = $creditCode ?: $posting->paymentAccountCode((int) $payment->company_id, $payment->payment_method_id);

        $vendor = (string) ($payment->vendor_name ?? '');

        return [
            'date' => (string) $payment->payment_date,
            'memo' => 'Bill payment '.$payment->payment_number.(! empty($payment->bill_number) ? ' for '.$payment->bill_number : '').($vendor !== '' ? ' - '.$vendor : ''),
            'lines' => [
                ['account_code' => '2100', 'debit' => $amount, 'credit' => 0, 'memo' => 'Paid '.$vendor.(! empty($payment->bill_number) ? ' '.$payment->bill_number : '')],
                ['account_code' => (string) $creditCode, 'debit' => 0, 'credit' => $amount, 'memo' => 'Bill payment '.$payment->payment_number.(! empty($payment->reference) ? ' ref '.$payment->reference : '')],
            ],
        ];
    }

    public function buildVendorOpeningEntry(object $vendor): ?array
    {
        $amount = (int) $vendor->opening_balance;

        if ($amount === 0) {
            return null;
        }

        $abs = abs($amount);

        return [
            'date' => (string) ($vendor->opening_balance_date ?: substr((string) $vendor->created_at, 0, 10)),
            'memo' => 'Opening balance - '.$vendor->name,
            'lines' => [
                ['account_code' => '3900', 'debit' => $amount > 0 ? $abs : 0, 'credit' => $amount < 0 ? $abs : 0, 'memo' => 'Vendor opening balance'],
                ['account_code' => '2100', 'debit' => $amount < 0 ? $abs : 0, 'credit' => $amount > 0 ? $abs : 0, 'memo' => 'Opening balance '.$vendor->name],
            ],
        ];
    }

    // ---------------------------------------------------------------- per-document sync

    /** @return string posted|removed|pending_approval */
    public function syncBill(int $id, int $companyId, ?array &$notes = null): string
    {
        $bill = DB::table('bills')
            ->leftJoin('vendors', 'vendors.id', '=', 'bills.vendor_id')
            ->where('bills.id', $id)
            ->select('bills.*', 'vendors.name as vendor_name')
            ->first();

        if (! $bill || $bill->status === 'DRAFT') {
            app(LedgerService::class)->replaceForSource($bill ? (int) $bill->company_id : $companyId, self::SOURCE_BILL, $id, null);

            return 'removed';
        }

        // Approvals module: an unapproved bill stays out of the ledger (no-op unless a rule matches)
        if (! \Modules\Approvals\Services\ApprovalGate::allowsPosting((int) $bill->company_id, 'bill', $id, (int) $bill->total, $bill->creator_id ? (int) $bill->creator_id : null)) {
            app(LedgerService::class)->replaceForSource((int) $bill->company_id, self::SOURCE_BILL, $id, null);

            return 'pending_approval';
        }

        $items = DB::table('bill_items')
            ->leftJoin('expense_categories', 'expense_categories.id', '=', 'bill_items.expense_category_id')
            ->where('bill_items.bill_id', $id)
            ->orderBy('bill_items.id')
            ->select('bill_items.*', 'expense_categories.name as category_name')
            ->get();
        $taxes = DB::table('bill_taxes')->where('bill_id', $id)->get();

        $built = $this->buildBillEntry($bill, $items, $taxes);
        $notes = $built['notes'];

        app(LedgerService::class)->replaceForSource((int) $bill->company_id, self::SOURCE_BILL, $id, $built['entry']);

        return $built['entry'] ? 'posted' : 'removed';
    }

    public function syncBillPayment(int $id, int $companyId): string
    {
        $payment = DB::table('bill_payments')
            ->leftJoin('bills', 'bills.id', '=', 'bill_payments.bill_id')
            ->leftJoin('vendors', 'vendors.id', '=', 'bill_payments.vendor_id')
            ->where('bill_payments.id', $id)
            ->select('bill_payments.*', 'bills.bill_number', 'vendors.name as vendor_name')
            ->first();

        if (! $payment) {
            app(LedgerService::class)->replaceForSource($companyId, self::SOURCE_BILL_PAYMENT, $id, null);

            return 'removed';
        }

        // Approvals module: an unapproved vendor payment stays out of the ledger
        if (! \Modules\Approvals\Services\ApprovalGate::allowsPosting((int) $payment->company_id, 'bill_payment', $id, (int) $payment->amount, $payment->creator_id ? (int) $payment->creator_id : null)) {
            app(LedgerService::class)->replaceForSource((int) $payment->company_id, self::SOURCE_BILL_PAYMENT, $id, null);

            return 'pending_approval';
        }

        $entry = $this->buildBillPaymentEntry($payment);
        app(LedgerService::class)->replaceForSource((int) $payment->company_id, self::SOURCE_BILL_PAYMENT, $id, $entry);

        return $entry ? 'posted' : 'removed';
    }

    public function syncVendorOpening(int $id, int $companyId): string
    {
        $vendor = DB::table('vendors')->where('id', $id)->first();

        if (! $vendor) {
            app(LedgerService::class)->replaceForSource($companyId, self::SOURCE_VENDOR_OPENING, $id, null);

            return 'removed';
        }

        $entry = $this->buildVendorOpeningEntry($vendor);
        app(LedgerService::class)->replaceForSource((int) $vendor->company_id, self::SOURCE_VENDOR_OPENING, $id, $entry);

        return $entry ? 'posted' : 'removed';
    }

    /**
     * Safe wrapper used by the request flow: failures must never break saving a document.
     */
    public function safely(string $what, int $id, int $companyId): void
    {
        try {
            if (! $this->enabled($companyId)) {
                return;
            }

            // Module licence (CLAUDE.md): posting stops for a company without the `accounting` module, but a REMOVAL
            // (the document is gone) is never gated so an existing journal can always be neutralised. Grandfathered
            // companies pass ModuleGate; the lookup fails open (PostingQueue::moduleAllows).
            $table = ['bill' => 'bills', 'bill_payment' => 'bill_payments', 'vendor_opening' => 'vendors'][$what] ?? null;
            if ($table && ! PostingQueue::moduleAllows($companyId) && DB::table($table)->where('id', $id)->exists()) {
                return;
            }

            if ($what === 'bill') {
                $this->syncBill($id, $companyId);
            } elseif ($what === 'bill_payment') {
                $this->syncBillPayment($id, $companyId);
            } elseif ($what === 'vendor_opening') {
                $this->syncVendorOpening($id, $companyId);
            }
        } catch (\Throwable $e) {
            \Log::channel('stderr')->error('purchase posting failed', [
                'type' => $what, 'id' => $id, 'company_id' => $companyId, 'error' => $e->getMessage(),
            ]);
        }
    }

    // ---------------------------------------------------------------- helpers

    protected function expenseCode(int $companyId, object $item, PostingService $posting): string
    {
        if (! empty($item->account_id)) {
            $code = Account::where('company_id', $companyId)->where('id', $item->account_id)->where('type', 'expense')->value('code');
            if ($code) {
                return (string) $code;
            }
        }

        return $posting->expenseAccountCode($companyId, $item->expense_category_id ?? null, $item->category_name ?? null);
    }

    protected function rate(object $doc): float
    {
        $rate = (float) ($doc->exchange_rate ?? 1);

        return $rate > 0 ? $rate : 1.0;
    }

    protected function money($amount, float $rate): int
    {
        return (int) round((int) $amount * $rate);
    }

    protected function truthy($v): bool
    {
        return $v === true || $v === 1 || $v === '1' || $v === 't' || $v === 'true';
    }

    /**
     * Largest-remainder split of $amount across $weights so the parts sum exactly to $amount.
     *
     * @return int[]
     */
    protected function allocate(int $amount, array $weights): array
    {
        $n = count($weights);
        $out = array_fill(0, $n, 0);
        $sum = array_sum($weights);

        if ($n === 0 || $amount === 0) {
            return $out;
        }

        if ($sum <= 0) {
            $out[0] = $amount;

            return $out;
        }

        $remainders = [];
        $given = 0;
        foreach ($weights as $i => $w) {
            $exact = $amount * $w / $sum;
            $out[$i] = (int) floor($exact);
            $remainders[$i] = $exact - $out[$i];
            $given += $out[$i];
        }

        arsort($remainders);
        foreach (array_keys($remainders) as $i) {
            if ($given >= $amount) {
                break;
            }
            $out[$i]++;
            $given++;
        }

        return $out;
    }
}
