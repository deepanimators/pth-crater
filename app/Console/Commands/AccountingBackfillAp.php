<?php

namespace Crater\Console\Commands;

use Crater\Services\Accounting\ApAgingService;
use Crater\Services\Accounting\PurchasePostingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AccountingBackfillAp extends Command
{
    protected $signature = 'accounting:backfill-ap {--company= : only this company id} {--dry-run : post inside a transaction that is rolled back}';

    protected $description = 'Post all vendor opening balances, bills and bill payments to the general ledger (idempotent) and reconcile Accounts Payable';

    public function handle(PurchasePostingService $posting, ApAgingService $aging)
    {
        $companies = DB::table('companies')->when($this->option('company'), function ($q, $id) {
            $q->where('id', $id);
        })->orderBy('id')->pluck('name', 'id');

        $ok = true;

        foreach ($companies as $companyId => $name) {
            $companyId = (int) $companyId;
            $this->line('');
            $this->info("== Company {$companyId}: {$name}".($this->option('dry-run') ? ' (dry run)' : ''));

            if (! $posting->enabled($companyId)) {
                $this->warn('accounting_enabled is NO - skipped');

                continue;
            }

            DB::beginTransaction();

            try {
                $counts = ['vendor_opening' => 0, 'bill' => 0, 'bill_payment' => 0];

                foreach (DB::table('vendors')->where('company_id', $companyId)->pluck('id') as $id) {
                    $counts['vendor_opening'] += $posting->syncVendorOpening((int) $id, $companyId) === 'posted' ? 1 : 0;
                }
                foreach (DB::table('bills')->where('company_id', $companyId)->orderBy('id')->pluck('id') as $id) {
                    $counts['bill'] += $posting->syncBill((int) $id, $companyId) === 'posted' ? 1 : 0;
                }
                foreach (DB::table('bill_payments')->where('company_id', $companyId)->orderBy('id')->pluck('id') as $id) {
                    $counts['bill_payment'] += $posting->syncBillPayment((int) $id, $companyId) === 'posted' ? 1 : 0;
                }

                // journals whose source row no longer exists
                $orphans = 0;
                foreach (['bill' => 'bills', 'bill_payment' => 'bill_payments', 'vendor_opening' => 'vendors'] as $type => $table) {
                    // reversal entries instead of hard deletes (history stays; locked periods are skipped)
                    $ids = DB::table('journal_entries')->where('company_id', $companyId)->where('source_type', $type)->where('status', 'posted')
                        ->whereNotExists(function ($q) use ($table) {
                            $q->select(DB::raw(1))->from($table)->whereColumn($table.'.id', 'journal_entries.source_id');
                        })
                        ->whereNotExists(function ($q) {
                            $q->select(DB::raw(1))->from('journal_entries as r')
                                ->whereColumn('r.reverses_entry_id', 'journal_entries.id')->where('r.status', 'posted');
                        })->distinct()->pluck('source_id');

                    foreach ($ids as $sourceId) {
                        try {
                            app(\Crater\Services\Accounting\LedgerService::class)->replaceForSource($companyId, $type, (int) $sourceId, null);
                            $orphans++;
                        } catch (\Crater\Services\Accounting\PeriodLockedException $e) {
                            // locked period: left for the owner
                        }
                    }
                }

                $report = $aging->report($companyId);
                $this->line('posted: '.json_encode($counts).", orphan journals reversed: {$orphans}");
                $this->line(sprintf(
                    'AP ledger %.2f | bills outstanding %.2f + vendor opening %.2f | difference %.2f',
                    $report['ledger_ap_balance'] / 100,
                    $report['totals']['total'] / 100,
                    $report['vendor_opening_balances'] / 100,
                    $report['difference'] / 100
                ));

                if ($report['difference'] !== 0) {
                    $ok = false;
                    $this->error('Accounts Payable does not reconcile for this company.');
                }

                $this->option('dry-run') ? DB::rollBack() : DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                $this->error('Failed: '.$e->getMessage());
                $ok = false;
            }
        }

        return $ok ? 0 : 1;
    }
}
