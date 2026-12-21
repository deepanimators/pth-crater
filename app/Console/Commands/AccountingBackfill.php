<?php

namespace Crater\Console\Commands;

use Crater\Services\Accounting\PostingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AccountingBackfill extends Command
{
    protected $signature = 'accounting:backfill {--company= : only this company id} {--dry-run : build and reconcile inside a transaction that is rolled back}';

    protected $description = 'Post all existing invoices, payments and expenses to the general ledger (idempotent) and reconcile';

    public function handle(PostingService $posting)
    {
        $companies = DB::table('companies')->when($this->option('company'), function ($q, $id) {
            $q->where('id', $id);
        })->orderBy('id')->pluck('name', 'id');

        $ok = true;

        foreach ($companies as $companyId => $name) {
            $this->line('');
            $this->info("== Company {$companyId}: {$name}".($this->option('dry-run') ? ' (dry run)' : ''));
            $ok = $this->backfillCompany($posting, (int) $companyId) && $ok;
        }

        return $ok ? 0 : 1;
    }

    protected function backfillCompany(PostingService $posting, int $companyId): bool
    {
        if (! $posting->enabled($companyId)) {
            $this->warn('accounting_enabled is NO - skipped');

            return true;
        }

        DB::beginTransaction();

        try {
            // make sure the chart exists, and expense accounts for every category
            \Crater\Services\Accounting\AccountResolver::byCode($companyId, '1200');

            $items = [];
            $notes = [];

            $invoices = DB::table('invoices')
                ->leftJoin('customers', 'customers.id', '=', 'invoices.customer_id')
                ->where('invoices.company_id', $companyId)
                ->select('invoices.*', 'customers.name as customer_name')
                ->orderBy('invoices.id')->get();
            $taxes = $posting->invoiceTaxRows($invoices->pluck('id')->all());

            $skippedDraft = 0;
            foreach ($invoices as $inv) {
                if ($inv->status === 'DRAFT') {
                    $skippedDraft++;
                    $items[] = ['source_type' => 'invoice', 'source_id' => $inv->id, 'entry' => null];
                    continue;
                }
                $built = $posting->buildInvoiceEntry($inv, $taxes->get($inv->id, collect()));
                $items[] = ['source_type' => 'invoice', 'source_id' => $inv->id, 'entry' => $built['entry']];
                foreach ($built['notes'] as $n) {
                    $notes[] = 'invoice '.$inv->invoice_number.' (#'.$inv->id.'): '.$n;
                }
            }

            $payments = DB::table('payments')
                ->leftJoin('invoices', 'invoices.id', '=', 'payments.invoice_id')
                ->where('payments.company_id', $companyId)
                ->select('payments.*', 'invoices.invoice_number')->orderBy('payments.id')->get();
            foreach ($payments as $p) {
                $items[] = ['source_type' => 'payment', 'source_id' => $p->id, 'entry' => $posting->buildPaymentEntry($p)];
            }

            $expenses = DB::table('expenses')
                ->leftJoin('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
                ->where('expenses.company_id', $companyId)
                ->select('expenses.*', 'expense_categories.name as category_name')->orderBy('expenses.id')->get();
            $expenseTaxes = $posting->expenseTaxRows($expenses->pluck('id')->all());
            foreach ($expenses as $e) {
                $items[] = ['source_type' => 'expense', 'source_id' => $e->id, 'entry' => $posting->buildExpenseEntry($e, $expenseTaxes->get($e->id))];
            }

            $orphans = $posting->purgeOrphans($companyId);
            $posted = $posting->bulkReplace($companyId, $items, false);

            $this->line("posted {$posted} journal entries ({$invoices->count()} invoices incl. {$skippedDraft} draft skipped, {$payments->count()} payments, {$expenses->count()} expenses); orphan journals removed: {$orphans}");

            $report = $this->reconcile($companyId, $notes);

            if ($this->option('dry-run')) {
                DB::rollBack();
                $this->warn('dry run - rolled back');
            } else {
                DB::commit();
                $this->info('committed');
            }

            return $report;
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('FAILED, rolled back: '.$e->getMessage());

            return false;
        }
    }

    protected function reconcile(int $companyId, array $notes): bool
    {
        $m = function (int $v) {
            return number_format($v / 100, 2);
        };
        $ok = true;

        $bal = function (string $where, string $side) use ($companyId) {
            return (int) DB::table('journal_lines')
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
                ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
                ->where('journal_lines.company_id', $companyId)->where('journal_entries.status', 'posted')
                ->whereRaw($where)
                ->selectRaw($side === 'dr' ? 'coalesce(sum(debit - credit),0) as v' : 'coalesce(sum(credit - debit),0) as v')->value('v');
        };

        $rows = [];
        $check = function (string $label, int $ledger, int $source) use (&$rows, &$ok, $m) {
            $diff = $ledger - $source;
            if ($diff !== 0) {
                $ok = false;
            }
            $rows[] = [$label, $m($ledger), $m($source), $m($diff), $diff === 0 ? 'OK' : 'DIFF'];
        };

        $arLedger = $bal("accounts.code = '1200'", 'dr');
        $arDue = (int) DB::table('invoices')->where('company_id', $companyId)->where('status', '!=', 'DRAFT')->sum('due_amount');
        $check('AR ledger vs sum(invoices.due_amount) non-draft', $arLedger, $arDue);

        $arFromDocs = (int) DB::table('invoices')->where('company_id', $companyId)->where('status', '!=', 'DRAFT')->sum('total')
            - (int) DB::table('payments')->where('company_id', $companyId)->sum('amount');
        $check('AR ledger vs invoices total - payments', $arLedger, $arFromDocs);

        $credits = $bal("accounts.code in ('4100','2200','2210','2220','2240','4950')", 'cr');
        $invTotal = (int) DB::table('invoices')->where('company_id', $companyId)->where('status', '!=', 'DRAFT')->sum('total');
        $check('Sales + tax + rounding credits vs invoices total', $credits, $invTotal);

        $cash = $bal("accounts.code in ('1100','1110','1120')", 'dr');
        $net = (int) DB::table('payments')->where('company_id', $companyId)->sum('amount') - (int) DB::table('expenses')->where('company_id', $companyId)->sum('amount');
        $check('Cash+bank+clearing vs payments - expenses', $cash, $net);

        $dr = (int) DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.company_id', $companyId)->where('journal_entries.status', 'posted')->sum('debit');
        $cr = (int) DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.company_id', $companyId)->where('journal_entries.status', 'posted')->sum('credit');
        $check('Trial balance debits vs credits', $dr, $cr);

        $count = function (string $type) use ($companyId) {
            return (int) DB::table('journal_entries')->where('company_id', $companyId)->where('source_type', $type)->where('status', 'posted')->count();
        };
        $rows[] = ['entries invoice/payment/expense', $count('invoice').' / '.$count('payment').' / '.$count('expense'),
            (int) DB::table('invoices')->where('company_id', $companyId)->where('status', '!=', 'DRAFT')->where('total', '>', 0)->count().' / '
            .(int) DB::table('payments')->where('company_id', $companyId)->where('amount', '>', 0)->count().' / '
            .(int) DB::table('expenses')->where('company_id', $companyId)->where('amount', '>', 0)->count(), '', ''];

        $this->table(['Check', 'Ledger', 'Source', 'Diff', ''], $rows);

        // per-invoice AR drift (ledger AR per invoice vs due_amount)
        $drift = DB::select("
            select i.id, i.invoice_number, i.total, i.due_amount,
                   coalesce((select sum(p.amount) from payments p where p.invoice_id = i.id),0) as paid
            from invoices i
            where i.company_id = ? and i.status != 'DRAFT'
              and i.due_amount != i.total - coalesce((select sum(p.amount) from payments p where p.invoice_id = i.id),0)
            order by i.id", [$companyId]);
        if ($drift) {
            $this->warn(count($drift).' invoice(s) whose due_amount != total - payments (imported data):');
            foreach (array_slice($drift, 0, 40) as $d) {
                $this->line(sprintf('  #%d %s total %s paid %s due_amount %s (expected %s)', $d->id, $d->invoice_number, $m((int) $d->total), $m((int) $d->paid), $m((int) $d->due_amount), $m((int) $d->total - (int) $d->paid)));
            }
        }

        if ($notes) {
            $this->warn(count($notes).' posting note(s):');
            foreach (array_slice(array_count_values(array_map(function ($n) {
                return preg_replace('/^invoice \S+ \(#\d+\): /', '', $n);
            }, $notes)), 0, 20, true) as $text => $n) {
                $this->line("  {$n} x {$text}");
            }
        }

        return $ok;
    }
}
