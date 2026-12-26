<?php

namespace Crater\Services\Accounting;

use Crater\Models\Account;
use Crater\Models\CompanySetting;
use Illuminate\Support\Facades\DB;

/**
 * Turns Crater documents into journal entries (accrual, Indian GST). One journal per source
 * document, replaced idempotently. All amounts are minor units in the company base currency.
 *
 * Invoice (not DRAFT):  Dr AR total | Cr Sales (sub_total - discount) | Cr CGST/SGST/IGST/Other tax | +/- Rounding
 * Payment:              Dr cash / bank / undeposited (by payment method) | Cr AR
 * Expense:              Dr expense account of the category | Cr cash / bank (by payment method)
 */
class PostingService
{
    public const EXPENSE_PARENT = '5200';

    /** @var array<string, string> */
    protected $expenseAccountCache = [];

    /** @var array<int, string> */
    protected $methodCodeCache = [];

    /** @var array<int, array> */
    protected $methodMapCache = [];

    /** @var array<int, array> */
    protected $taxMapCache = [];

    public function enabled(int $companyId): bool
    {
        return CompanySetting::getSetting('accounting_enabled', $companyId) !== 'NO';
    }

    // ---------------------------------------------------------------- entry builders (pure)

    /**
     * @return array{entry:?array,notes:array<int,string>}
     */
    public function buildInvoiceEntry(object $inv, $taxRows): array
    {
        $notes = [];
        $base = $this->useBase($inv);
        $total = (int) ($base ? $inv->base_total : $inv->total);
        $subTotal = (int) ($base ? $inv->base_sub_total : $inv->sub_total);
        $discount = (int) ($base ? $inv->base_discount_val : $inv->discount_val);

        if ($total <= 0) {
            return ['entry' => null, 'notes' => ['zero total']];
        }

        $sales = $subTotal - $discount;
        $taxByAccount = [];
        $taxSum = 0;

        foreach ($taxRows as $tax) {
            $amount = (int) ($base && $tax->base_amount ? $tax->base_amount : $tax->amount);
            if ($amount === 0) {
                continue;
            }
            $code = $this->taxAccountCode((string) $tax->name, (int) ($inv->company_id ?? 0), $tax->tax_type_id ?? null);
            $taxByAccount[$code] = ($taxByAccount[$code] ?? 0) + $amount;
            $taxSum += $amount;

            if ($code === '2240') {
                $notes[] = 'combined/other tax "'.$tax->name.'" posted to Other Taxes Payable';
            }
        }

        $lines = [[
            'account_code' => '1200',
            'debit' => $total,
            'credit' => 0,
            'customer_id' => $inv->customer_id,
            'memo' => 'Invoice '.$inv->invoice_number,
        ]];

        if ($sales > 0) {
            $lines[] = ['account_code' => '4100', 'debit' => 0, 'credit' => $sales, 'memo' => 'Sales'];
        } elseif ($sales < 0) {
            $lines[] = ['account_code' => '4100', 'debit' => -$sales, 'credit' => 0, 'memo' => 'Sales'];
        }

        foreach ($taxByAccount as $code => $amount) {
            $lines[] = [
                'account_code' => $code,
                'debit' => $amount < 0 ? -$amount : 0,
                'credit' => $amount > 0 ? $amount : 0,
                'memo' => 'Tax',
            ];
        }

        $diff = $total - ($sales + $taxSum);
        if ($diff !== 0) {
            $lines[] = [
                'account_code' => '4950',
                'debit' => $diff < 0 ? -$diff : 0,
                'credit' => $diff > 0 ? $diff : 0,
                'memo' => 'Rounding',
            ];
            if (abs($diff) > 100) {
                $notes[] = 'rounding difference '.number_format($diff / 100, 2).' (total vs sales+tax)';
            }
        }

        if (strpos((string) $inv->invoice_number, 'BOS-') === 0 && $taxSum !== 0) {
            $notes[] = 'Bill of Supply carries tax '.number_format($taxSum / 100, 2);
        }

        return ['entry' => [
            'date' => (string) $inv->invoice_date,
            'memo' => 'Invoice '.$inv->invoice_number.(! empty($inv->customer_name) ? ' - '.$inv->customer_name : ''),
            'lines' => $lines,
        ], 'notes' => $notes];
    }

    public function buildPaymentEntry(object $payment): ?array
    {
        $amount = (int) ($this->useBase($payment) && $payment->base_amount ? $payment->base_amount : $payment->amount);

        if ($amount <= 0) {
            return null;
        }

        return [
            'date' => (string) $payment->payment_date,
            'memo' => 'Payment '.$payment->payment_number.(! empty($payment->invoice_number) ? ' for '.$payment->invoice_number : ''),
            'lines' => [
                ['account_code' => $this->paymentAccountCode((int) $payment->company_id, $payment->payment_method_id), 'debit' => $amount, 'credit' => 0, 'memo' => 'Payment received'],
                ['account_code' => '1200', 'debit' => 0, 'credit' => $amount, 'customer_id' => $payment->customer_id, 'memo' => 'Payment '.$payment->payment_number],
            ],
        ];
    }

    /**
     * @param \Illuminate\Support\Collection|array|null $taxes expense_taxes rows (GST contained in the amount); when
     *        present the eligible part is posted to 1300 Input GST and the rest stays in the expense
     */
    public function buildExpenseEntry(object $expense, $taxes = null): ?array
    {
        $amount = (int) ($this->useBase($expense) && $expense->base_amount ? $expense->base_amount : $expense->amount);

        if ($amount <= 0) {
            return null;
        }

        $account = $this->expenseAccountCode((int) $expense->company_id, $expense->expense_category_id, $expense->category_name ?? null);

        // GST split: Dr Input GST per tax name (eligible only), expense = amount - input GST
        $inputGst = [];
        $rate = $this->useBase($expense) && (int) $expense->amount !== 0 ? $amount / (int) $expense->amount : 1.0;
        foreach (collect($taxes ?: []) as $tax) {
            $eligible = $tax->itc_eligible === true || $tax->itc_eligible === 1 || $tax->itc_eligible === '1' || $tax->itc_eligible === 't' || $tax->itc_eligible === 'true';
            $part = (int) round((int) $tax->amount * $rate);
            if ($eligible && $part > 0) {
                $inputGst[(string) $tax->name] = ($inputGst[(string) $tax->name] ?? 0) + $part;
            }
        }
        $inputTotal = min(array_sum($inputGst), $amount);
        if ($inputTotal < array_sum($inputGst)) {
            $inputGst = [];  // inconsistent split (more GST than the amount): ignore rather than post a negative expense
            $inputTotal = 0;
        }

        $lines = [
            ['account_code' => $account, 'debit' => $amount - $inputTotal, 'credit' => 0, 'customer_id' => $expense->customer_id, 'memo' => 'Expense'],
        ];
        foreach ($inputGst as $name => $part) {
            $lines[] = ['account_code' => '1300', 'debit' => $part, 'credit' => 0, 'memo' => 'Input '.$name];
        }
        $lines[] = ['account_code' => $this->paymentAccountCode((int) $expense->company_id, $expense->payment_method_id), 'debit' => 0, 'credit' => $amount, 'memo' => 'Paid'];

        return [
            'date' => (string) $expense->expense_date,
            'memo' => 'Expense'.(! empty($expense->category_name) ? ' - '.$expense->category_name : '').(! empty($expense->notes) ? ': '.mb_substr(strip_tags((string) $expense->notes), 0, 80) : ''),
            'lines' => $lines,
        ];
    }

    /** expense_taxes rows of the given expenses, keyed by expense id (empty before the migration ran) */
    public function expenseTaxRows(array $expenseIds)
    {
        if (! $expenseIds) {
            return collect();
        }

        try {
            if (! \Illuminate\Support\Facades\Schema::hasTable('expense_taxes')) {
                return collect();
            }

            $rows = collect();
            foreach (array_chunk($expenseIds, 400) as $chunk) {
                $rows = $rows->merge(DB::table('expense_taxes')->whereIn('expense_id', $chunk)->get());
            }

            return $rows->groupBy('expense_id');
        } catch (\Throwable $e) {
            return collect();
        }
    }

    // ---------------------------------------------------------------- per-document sync

    /** @return string posted|removed|skipped */
    public function syncInvoice(int $id, int $companyId, ?array &$notes = null): string
    {
        $inv = DB::table('invoices')
            ->leftJoin('customers', 'customers.id', '=', 'invoices.customer_id')
            ->where('invoices.id', $id)
            ->select('invoices.*', 'customers.name as customer_name')
            ->first();

        if (! $inv) {
            app(LedgerService::class)->replaceForSource($companyId, 'invoice', $id, null);
            $this->purgeOrphans($companyId);

            return 'removed';
        }

        $companyId = (int) $inv->company_id;

        if ($inv->status === 'DRAFT') {
            app(LedgerService::class)->replaceForSource($companyId, 'invoice', $id, null);

            return 'removed';
        }

        $taxRows = $this->invoiceTaxRows([$id])->get($id, collect());
        $built = $this->buildInvoiceEntry($inv, $taxRows);
        $notes = $built['notes'];

        app(LedgerService::class)->replaceForSource($companyId, 'invoice', $id, $built['entry']);

        return $built['entry'] ? 'posted' : 'removed';
    }

    public function syncPayment(int $id, int $companyId, ?array &$notes = null): string
    {
        $payment = DB::table('payments')
            ->leftJoin('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->where('payments.id', $id)
            ->select('payments.*', 'invoices.invoice_number')
            ->first();

        if (! $payment) {
            app(LedgerService::class)->replaceForSource($companyId, 'payment', $id, null);

            return 'removed';
        }

        $entry = $this->buildPaymentEntry($payment);
        app(LedgerService::class)->replaceForSource((int) $payment->company_id, 'payment', $id, $entry);

        return $entry ? 'posted' : 'removed';
    }

    public function syncExpense(int $id, int $companyId, ?array &$notes = null): string
    {
        $expense = DB::table('expenses')
            ->leftJoin('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
            ->where('expenses.id', $id)
            ->select('expenses.*', 'expense_categories.name as category_name')
            ->first();

        if (! $expense) {
            app(LedgerService::class)->replaceForSource($companyId, 'expense', $id, null);

            return 'removed';
        }

        // Approvals module: an unapproved expense stays out of the ledger (no-op unless a rule matches)
        if (! \Modules\Approvals\Services\ApprovalGate::allowsPosting((int) $expense->company_id, 'expense', $id, (int) $expense->amount, ! empty($expense->creator_id) ? (int) $expense->creator_id : null)) {
            app(LedgerService::class)->replaceForSource((int) $expense->company_id, 'expense', $id, null);

            return 'pending_approval';
        }

        $entry = $this->buildExpenseEntry($expense, $this->expenseTaxRows([(int) $id])->get((int) $id));
        app(LedgerService::class)->replaceForSource((int) $expense->company_id, 'expense', $id, $entry);

        return $entry ? 'posted' : 'removed';
    }

    /**
     * Tax rows of invoices, keyed by invoice id. Imported rows carry invoice_id; rows Crater writes for
     * per-item taxes only carry invoice_item_id, so both ways of belonging to an invoice are covered
     * (a row matching both is returned once).
     *
     * @param  array<int,int>  $invoiceIds
     * @return \Illuminate\Support\Collection
     */
    public function invoiceTaxRows(array $invoiceIds)
    {
        if (! $invoiceIds) {
            return collect();
        }

        $rows = collect();
        foreach (array_chunk($invoiceIds, 400) as $chunk) {
            $rows = $rows->merge(DB::table('taxes')
                ->leftJoin('invoice_items', 'invoice_items.id', '=', 'taxes.invoice_item_id')
                ->where(function ($q) use ($chunk) {
                    $q->whereIn('taxes.invoice_id', $chunk)->orWhereIn('invoice_items.invoice_id', $chunk);
                })
                ->get(['taxes.name', 'taxes.tax_type_id', 'taxes.amount', 'taxes.base_amount', DB::raw('coalesce(taxes.invoice_id, invoice_items.invoice_id) as owner_invoice_id')]));
        }

        return $rows->groupBy('owner_invoice_id');
    }

    // ---------------------------------------------------------------- bulk (backfill)

    /**
     * Replace the journals of many sources in one go (few queries): used by the backfill. Each item is
     * ['source_type','source_id','entry'=>array|null]. Returns number of entries posted.
     */
    public function bulkReplace(int $companyId, array $items, bool $lock = true, bool $ignoreLock = false): int
    {
        $items = $this->gateByApprovals($companyId, $items);

        return DB::transaction(function () use ($companyId, $items, $lock, $ignoreLock) {
            if ($lock) {
                // serialises JE numbering; the maintenance backfill runs without it (no concurrent writers)
                DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');
            }

            // Maintenance rebuild (the only remaining hard delete): replaces previous postings of those sources
            // together with the reversal entries that pointed at them, so no orphan reversal skews the books.
            // Locked periods are refused unless $ignoreLock (owner-confirmed backfill). On Postgres the
            // immutability triggers (migration 2026_12_27_100000) accept this only with the maintenance flag.
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::select("select set_config('app.ledger_maintenance', 'on', true)");
            }

            $bySource = [];
            foreach ($items as $it) {
                $bySource[$it['source_type']][] = $it['source_id'];
            }
            foreach ($bySource as $type => $ids) {
                foreach (array_chunk($ids, 500) as $chunk) {
                    $old = DB::table('journal_entries')->where('company_id', $companyId)
                        ->where('source_type', $type)->whereIn('source_id', $chunk);

                    if (! $ignoreLock && ($lockedUntil = PeriodLock::lockedUntil($companyId))) {
                        if ((clone $old)->where('entry_date', '<=', $lockedUntil)->exists()) {
                            throw new PeriodLockedException($lockedUntil);
                        }
                    }

                    $oldIds = (clone $old)->pluck('id')->all();
                    if ($oldIds) {
                        DB::table('journal_entries')->where('company_id', $companyId)->whereIn('reverses_entry_id', $oldIds)->delete();
                        DB::table('journal_entries')->where('company_id', $companyId)->whereIn('id', $oldIds)->delete();
                    }
                }
            }

            if (! $ignoreLock && ($lockedUntil = PeriodLock::lockedUntil($companyId))) {
                foreach ($items as $it) {
                    if (! empty($it['entry']) && PeriodLock::isLockedAgainst($lockedUntil, (string) $it['entry']['date'])) {
                        throw new PeriodLockedException($lockedUntil);
                    }
                }
            }

            $max = (int) DB::table('journal_entries')->where('company_id', $companyId)
                ->whereRaw("number ~ '^JE-[0-9]+$'")
                ->selectRaw('max(cast(substring(number from 4) as bigint)) as n')->value('n');

            $now = now()->toDateTimeString();
            $codeToId = Account::where('company_id', $companyId)->pluck('id', 'code')->all();

            $prepared = [];
            foreach ($items as $it) {
                if (empty($it['entry'])) {
                    continue;
                }

                $entry = $it['entry'];
                $lines = [];
                foreach ($entry['lines'] as $line) {
                    $debit = (int) ($line['debit'] ?? 0);
                    $credit = (int) ($line['credit'] ?? 0);
                    if ($debit === 0 && $credit === 0) {
                        continue;
                    }
                    if (! isset($codeToId[$line['account_code']])) {
                        throw new LedgerException('Account '.$line['account_code'].' missing for company '.$companyId);
                    }
                    $lines[] = [
                        'account_id' => $codeToId[$line['account_code']],
                        'debit' => $debit,
                        'credit' => $credit,
                        'memo' => $line['memo'] ?? null,
                        'customer_id' => $line['customer_id'] ?? null,
                    ];
                }

                $debits = array_sum(array_column($lines, 'debit'));
                $credits = array_sum(array_column($lines, 'credit'));
                if ($debits !== $credits || $debits <= 0 || count($lines) < 2) {
                    throw new LedgerException('Unbalanced entry for '.$it['source_type'].' #'.$it['source_id'].": {$debits} vs {$credits}");
                }

                $prepared[] = ['it' => $it, 'entry' => $entry, 'lines' => $lines, 'debits' => $debits];
            }

            // a few multi-row inserts (RETURNING id keeps insertion order) instead of 2 queries per entry
            foreach (array_chunk($prepared, 100) as $chunk) {
                $binds = [];
                $values = [];
                foreach ($chunk as $p) {
                    $values[] = '(?,?,?,?,?,?,?,?,?,?,?)';
                    array_push($binds, $companyId, $p['entry']['date'], 'JE-'.str_pad((string) ++$max, 6, '0', STR_PAD_LEFT),
                        $p['entry']['memo'] ?? null, $p['it']['source_type'], $p['it']['source_id'], 'posted',
                        $p['debits'], $p['debits'], $now, $now);
                }
                $ids = array_map(function ($r) {
                    return $r->id;
                }, DB::select('insert into journal_entries (company_id, entry_date, number, memo, source_type, source_id, status, total_debit, total_credit, created_at, updated_at) values '.implode(',', $values).' returning id', $binds));

                $rows = [];
                foreach ($chunk as $i => $p) {
                    foreach ($p['lines'] as $n => $l) {
                        $rows[] = $l + ['journal_entry_id' => $ids[$i], 'company_id' => $companyId, 'line_no' => $n + 1, 'created_at' => $now, 'updated_at' => $now];
                    }
                }
                foreach (array_chunk($rows, 300) as $lineChunk) {
                    DB::table('journal_lines')->insert($lineChunk);
                }
            }

            $posted = count($prepared);

            return $posted;
        });
    }

    /**
     * Same Approvals check as syncExpense() for the bulk/backfill path: an expense whose entry would be posted but
     * that is not approved (a request is opened on first sight) gets a null entry, i.e. stays out of the ledger.
     * No-op unless the Approvals module is active for the company.
     *
     * @param  array<int,array{source_type:string,source_id:int,entry:?array}>  $items
     */
    public function gateByApprovals(int $companyId, array $items): array
    {
        if (! \Modules\Approvals\Services\ApprovalGate::active($companyId)) {
            return $items;
        }

        foreach ($items as $i => $it) {
            if ($it['source_type'] !== 'expense' || empty($it['entry'])) {
                continue;
            }
            $expense = DB::table('expenses')->where('company_id', $companyId)->where('id', $it['source_id'])->first(['amount', 'creator_id']);
            if ($expense && ! \Modules\Approvals\Services\ApprovalGate::allowsPosting($companyId, 'expense', (int) $it['source_id'], (int) $expense->amount, ! empty($expense->creator_id) ? (int) $expense->creator_id : null)) {
                $items[$i]['entry'] = null;
            }
        }

        return $items;
    }

    /**
     * Delete journals of documents that no longer exist (e.g. payments removed together with their invoice).
     */
    public function purgeOrphans(int $companyId): int
    {
        $n = 0;
        $ledger = app(LedgerService::class);

        foreach (['invoice' => 'invoices', 'payment' => 'payments', 'expense' => 'expenses'] as $type => $table) {
            $ids = DB::table('journal_entries')
                ->where('company_id', $companyId)
                ->where('source_type', $type)
                ->where('status', 'posted')
                ->whereNotExists(function ($q) use ($table) {
                    $q->select(DB::raw(1))->from($table)->whereColumn($table.'.id', 'journal_entries.source_id');
                })
                ->whereNotExists(function ($q) {
                    // already neutralised by a posted reversal: nothing left to do for this entry
                    $q->select(DB::raw(1))->from('journal_entries as r')
                        ->whereColumn('r.reverses_entry_id', 'journal_entries.id')->where('r.status', 'posted');
                })
                ->distinct()->pluck('source_id');

            // reversal entries (not deletes): history stays; a locked period leaves that source for the owner
            foreach ($ids as $sourceId) {
                try {
                    $ledger->replaceForSource($companyId, $type, (int) $sourceId, null);
                    $n++;
                } catch (PeriodLockedException $e) {
                    // skipped on purpose
                }
            }
        }

        return $n;
    }

    // ---------------------------------------------------------------- account mapping

    /**
     * Account code of a tax line. Resolution order:
     *  1. explicit mapping: company setting `accounting_tax_account_map` = {"<tax_type_id>": "<account code>"};
     *  2. the row's own GST component (sales_note_taxes.gst_component: CGST|SGST|IGST|CESS|OTHER);
     *  3. legacy fallback by tax-type NAME (kept only so unmapped existing types post as before);
     *  4. 2240 Other Taxes Payable.
     * A combined "GST 18%" type has no component, so map it (or split it into CGST/SGST types) to reach the GSTR-3B accounts.
     */
    public function taxAccountCode(string $name, ?int $companyId = null, $taxTypeId = null, ?string $component = null): string
    {
        if ($companyId && $taxTypeId) {
            $map = $this->taxMapCache[$companyId] ?? $this->taxMapCache[$companyId] = (json_decode((string) CompanySetting::getSetting('accounting_tax_account_map', $companyId), true) ?: []);

            if (! empty($map[$taxTypeId])) {
                return (string) $map[$taxTypeId];
            }
        }

        $byComponent = ['CGST' => '2200', 'SGST' => '2210', 'UTGST' => '2210', 'IGST' => '2220'][strtoupper((string) $component)] ?? null;
        if ($byComponent) {
            return $byComponent;
        }

        $n = strtoupper($name);

        if (strpos($n, 'CGST') !== false) {
            return '2200';
        }
        if (strpos($n, 'SGST') !== false || strpos($n, 'UTGST') !== false) {
            return '2210';
        }
        if (strpos($n, 'IGST') !== false) {
            return '2220';
        }

        return '2240';
    }

    public function paymentAccountCode(int $companyId, $methodId): string
    {
        if (! $methodId) {
            return '1110';
        }

        $map = $this->methodMapCache[$companyId] ?? $this->methodMapCache[$companyId] = (json_decode((string) CompanySetting::getSetting('accounting_payment_account_map', $companyId), true) ?: []);
        if (isset($map[$methodId])) {
            return (string) $map[$methodId];
        }

        return $this->methodCodeCache[$methodId] ?? $this->methodCodeCache[$methodId] = $this->methodCodeByName($methodId);
    }

    protected function methodCodeByName($methodId): string
    {
        $m = DB::table('payment_methods')->where('id', $methodId)->first(['name', 'driver']);
        $name = strtolower((string) ($m->name ?? ''));

        if (strpos($name, 'cash') !== false) {
            return '1100';
        }
        if (preg_match('/razorpay|stripe|paypal|paytm|phonepe|payu|cashfree|gateway/', $name)) {
            return '1120';
        }

        return '1110';
    }

    public function expenseAccountCode(int $companyId, $categoryId, ?string $categoryName): string
    {
        if (! $categoryId || ! $categoryName) {
            return '5900';
        }

        $key = $companyId.':'.$categoryId;
        if (isset($this->expenseAccountCache[$key])) {
            return $this->expenseAccountCache[$key];
        }

        $existing = Account::where('company_id', $companyId)
            ->where('type', 'expense')
            ->whereRaw('lower(name) = ?', [mb_strtolower($categoryName)])
            ->first();

        if (! $existing) {
            $parent = Account::where('company_id', $companyId)->where('code', self::EXPENSE_PARENT)->first();
            $max = Account::where('company_id', $companyId)->whereRaw("code ~ '^5[4-8][0-9][0-9]$'")->max('code');
            $code = (string) ($max ? ((int) $max + 10) : 5400);

            $existing = Account::create([
                'company_id' => $companyId,
                'parent_id' => $parent ? $parent->id : null,
                'code' => $code,
                'name' => $categoryName,
                'type' => 'expense',
                'subtype' => 'operating_expense',
                'is_system' => false,
                'is_active' => true,
                'description' => 'Auto-created for expense category',
            ]);
            AccountResolver::flush();
        }

        return $this->expenseAccountCache[$key] = $existing->code;
    }

    protected function useBase(object $doc): bool
    {
        $rate = (float) ($doc->exchange_rate ?? 1);

        return $rate > 0 && abs($rate - 1) > 1e-9;
    }
}
