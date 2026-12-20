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
            $code = $this->taxAccountCode((string) $tax->name);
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

    public function buildExpenseEntry(object $expense): ?array
    {
        $amount = (int) ($this->useBase($expense) && $expense->base_amount ? $expense->base_amount : $expense->amount);

        if ($amount <= 0) {
            return null;
        }

        $account = $this->expenseAccountCode((int) $expense->company_id, $expense->expense_category_id, $expense->category_name ?? null);

        return [
            'date' => (string) $expense->expense_date,
            'memo' => 'Expense'.(! empty($expense->category_name) ? ' - '.$expense->category_name : '').(! empty($expense->notes) ? ': '.mb_substr(strip_tags((string) $expense->notes), 0, 80) : ''),
            'lines' => [
                ['account_code' => $account, 'debit' => $amount, 'credit' => 0, 'customer_id' => $expense->customer_id, 'memo' => 'Expense'],
                ['account_code' => $this->paymentAccountCode((int) $expense->company_id, $expense->payment_method_id), 'debit' => 0, 'credit' => $amount, 'memo' => 'Paid'],
            ],
        ];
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

        $taxRows = DB::table('taxes')->where('invoice_id', $id)->get(['name', 'amount', 'base_amount']);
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

        $entry = $this->buildExpenseEntry($expense);
        app(LedgerService::class)->replaceForSource((int) $expense->company_id, 'expense', $id, $entry);

        return $entry ? 'posted' : 'removed';
    }

    // ---------------------------------------------------------------- bulk (backfill)

    /**
     * Replace the journals of many sources in one go (few queries): used by the backfill. Each item is
     * ['source_type','source_id','entry'=>array|null]. Returns number of entries posted.
     */
    public function bulkReplace(int $companyId, array $items): int
    {
        return DB::transaction(function () use ($companyId, $items) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');

            // delete previous postings for those sources
            $bySource = [];
            foreach ($items as $it) {
                $bySource[$it['source_type']][] = $it['source_id'];
            }
            foreach ($bySource as $type => $ids) {
                foreach (array_chunk($ids, 500) as $chunk) {
                    DB::table('journal_entries')->where('company_id', $companyId)
                        ->where('source_type', $type)->whereIn('source_id', $chunk)->delete();
                }
            }

            $max = (int) DB::table('journal_entries')->where('company_id', $companyId)
                ->whereRaw("number ~ '^JE-[0-9]+$'")
                ->selectRaw('max(cast(substring(number from 4) as bigint)) as n')->value('n');

            $posted = 0;
            $now = now();
            $codeToId = Account::where('company_id', $companyId)->pluck('id', 'code')->all();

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

                $entryId = DB::table('journal_entries')->insertGetId([
                    'company_id' => $companyId,
                    'entry_date' => $entry['date'],
                    'number' => 'JE-'.str_pad((string) ++$max, 6, '0', STR_PAD_LEFT),
                    'memo' => $entry['memo'] ?? null,
                    'source_type' => $it['source_type'],
                    'source_id' => $it['source_id'],
                    'status' => 'posted',
                    'total_debit' => $debits,
                    'total_credit' => $credits,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $rows = [];
                foreach ($lines as $i => $l) {
                    $rows[] = $l + ['journal_entry_id' => $entryId, 'company_id' => $companyId, 'line_no' => $i + 1, 'created_at' => $now, 'updated_at' => $now];
                }
                DB::table('journal_lines')->insert($rows);
                $posted++;
            }

            return $posted;
        });
    }

    /**
     * Delete journals of documents that no longer exist (e.g. payments removed together with their invoice).
     */
    public function purgeOrphans(int $companyId): int
    {
        $n = 0;
        foreach (['invoice' => 'invoices', 'payment' => 'payments', 'expense' => 'expenses'] as $type => $table) {
            $n += DB::table('journal_entries')
                ->where('company_id', $companyId)
                ->where('source_type', $type)
                ->whereNotExists(function ($q) use ($table) {
                    $q->select(DB::raw(1))->from($table)->whereColumn($table.'.id', 'journal_entries.source_id');
                })
                ->delete();
        }

        return $n;
    }

    // ---------------------------------------------------------------- account mapping

    public function taxAccountCode(string $name): string
    {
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

        $map = json_decode((string) CompanySetting::getSetting('accounting_payment_account_map', $companyId), true) ?: [];
        if (isset($map[$methodId])) {
            return (string) $map[$methodId];
        }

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
