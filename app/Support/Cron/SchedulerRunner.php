<?php

namespace Crater\Support\Cron;

use Carbon\Carbon;
use Crater\Models\Estimate;
use Crater\Models\Invoice;
use Crater\Models\RecurringInvoice;
use Crater\Support\Modules\EntitlementService;
use Crater\Support\Modules\UsageReporter;
use Illuminate\Support\Facades\DB;

/**
 * C2 — the scheduler for hosts without `schedule:run` (Vercel: QUEUE=sync, no cron daemon).
 * Triggered over HTTP (GET|POST /internal/cron/run, guarded by CRON_SECRET), it runs, in order:
 *   1. due recurring invoices   2. overdue invoices   3. expired estimates
 *   4. marketplace licence refresh   5. usage spool flush   6. ledger posting outbox retry   7. housekeeping (expired idempotency keys / old inbox rows)
 *
 * Guarantees
 *  - locked   : a TTL lease (CronLease) so two triggers never overlap; a busy run answers `busy`
 *  - bounded  : a wall-clock budget (CRON_MAX_SECONDS, default 40) is checked between tasks and items;
 *               work left over is picked up by the next trigger (`truncated: true`)
 *  - idempotent: every recurring invoice is CLAIMED with a compare-and-swap on next_invoice_at before it
 *               is generated, so a retry/overlap can never create the same invoice twice
 */
class SchedulerRunner
{
    protected $started;
    protected $budget;

    /** Max recurring invoices generated per run (the rest waits for the next run). */
    protected $recurringBatch = 50;

    public function run(?int $budgetSeconds = null, float $lockWait = 0): array
    {
        $this->started = microtime(true);
        $this->budget = max(1, $budgetSeconds ?? (int) config('cron.max_seconds', 40));

        try {
            $lease = new CronLease('scheduler');
            $ttl = $this->budget + 60;
            if (! $lease->acquire($ttl, $lockWait)) {
                return ['ok' => true, 'status' => 'busy', 'tasks' => []];
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 'lock_unavailable', 'error' => 'cron_leases table missing or DB down', 'tasks' => []];
        }

        $tasks = [];
        $truncated = false;

        try {
            foreach ($this->taskList() as $name => $task) {
                if ($this->timeLeft() <= 0) {
                    $truncated = true;
                    $tasks[$name] = ['skipped' => 'budget'];
                    continue;
                }

                try {
                    $tasks[$name] = $task();
                } catch (\Throwable $e) {
                    $tasks[$name] = ['error' => substr($e->getMessage(), 0, 200)];
                }

                if (! empty($tasks[$name]['truncated'])) {
                    $truncated = true;
                }
            }
        } finally {
            $result = ['ok' => true, 'status' => 'done', 'truncated' => $truncated,
                'elapsed_ms' => (int) round((microtime(true) - $this->started) * 1000), 'tasks' => $tasks];
            $lease->release($result);
        }

        return $result;
    }

    /** @return array<string,callable> */
    protected function taskList(): array
    {
        return [
            'recurring_invoices' => function () {
                return $this->recurringInvoices();
            },
            'overdue_invoices' => function () {
                return $this->overdueInvoices();
            },
            'expired_estimates' => function () {
                return $this->expiredEstimates();
            },
            'module_refresh' => function () {
                $r = app(EntitlementService::class)->refresh(true);

                return ['ok' => $r['ok'], 'error' => $r['error'], 'changed' => $r['changed']];
            },
            'usage_flush' => function () {
                return app(UsageReporter::class)->flush($this->timeLeft());
            },
            'posting_outbox' => function () {
                $r = app(\Crater\Services\Accounting\PostingOutbox::class)->drain(min(20, max(1, $this->timeLeft() - 5)));

                return $r;
            },
            // module public-api: signed outbound webhooks (outbox drain, retries with backoff)
            'webhook_deliveries' => function () {
                if (! class_exists(\Modules\PublicApi\Support\WebhookDispatcher::class)) {
                    return ['skipped' => 'module_missing'];
                }

                return (new \Modules\PublicApi\Support\WebhookDispatcher())->drain(min(25, $this->timeLeft()));
            },
            'gst_compliance' => function () {
                // GSP outbox (e-invoice / e-way bill / IMS retries) + e-way bill expiry sweep; gated per company inside
                return class_exists(\Modules\GstCompliance\Outbox\OutboxRunner::class)
                    ? \Modules\GstCompliance\Outbox\OutboxRunner::run($this->timeLeft())
                    : ['skipped' => 'module_missing'];
            },
            'housekeeping' => function () {
                return $this->housekeeping();
            },
        ];
    }

    protected function timeLeft(): float
    {
        return $this->budget - (microtime(true) - $this->started);
    }

    // -- 1. recurring invoices ------------------------------------------------------------------

    public function recurringInvoices(?Carbon $now = null): array
    {
        $now = $now ?? Carbon::now();
        $generated = 0;
        $failed = 0;
        $skipped = 0;

        $due = RecurringInvoice::where('status', 'ACTIVE')
            ->whereNotNull('next_invoice_at')
            ->where('next_invoice_at', '<=', $now->format('Y-m-d H:i:s'))
            ->orderBy('next_invoice_at')
            ->limit($this->recurringBatch)
            ->get();

        foreach ($due as $recurring) {
            if ($this->timeLeft() <= 5) {
                return ['generated' => $generated, 'failed' => $failed, 'skipped' => $skipped, 'truncated' => true];
            }

            $old = $recurring->getRawOriginal('next_invoice_at');
            $startsAt = Carbon::parse($recurring->starts_at);
            $next = RecurringInvoice::getNextInvoiceDate($recurring->frequency, $now->greaterThan($startsAt) ? $now : $startsAt);

            // Compare-and-swap claim: only the caller that moves next_invoice_at wins this occurrence.
            $claimed = DB::table('recurring_invoices')->where('id', $recurring->id)->where('next_invoice_at', $old)
                ->update(['next_invoice_at' => $next]);

            if (! $claimed) {
                $skipped++;
                continue;
            }

            try {
                $this->generate($recurring);

                // generateInvoice() recomputes next_invoice_at from starts_at (stays in the past for old
                // schedules); keep the claimed future date unless the schedule completed.
                $fresh = DB::table('recurring_invoices')->where('id', $recurring->id)->first();
                if ($fresh && $fresh->status === 'ACTIVE') {
                    DB::table('recurring_invoices')->where('id', $recurring->id)->update(['next_invoice_at' => $next]);
                }
                $generated++;
            } catch (\Throwable $e) {
                DB::table('recurring_invoices')->where('id', $recurring->id)->update(['next_invoice_at' => $old]); // retry next run
                $failed++;
            }
        }

        return ['generated' => $generated, 'failed' => $failed, 'skipped' => $skipped];
    }

    /** Seam for tests. */
    protected function generate(RecurringInvoice $recurring): void
    {
        $recurring->generateInvoice();
    }

    // -- 2/3. status sweeps -----------------------------------------------------------------------

    /**
     * Plain bulk UPDATEs (no model events): flipping the `overdue` / `EXPIRED` flag does not change any
     * amount, so it must not re-run ledger posting observers for hundreds of documents on a 300 s function.
     * Capped per run (500); the rest is picked up by the next trigger.
     */
    protected function overdueInvoices(): array
    {
        $ids = Invoice::whereNotIn('status', [Invoice::STATUS_COMPLETED, Invoice::STATUS_DRAFT])
            ->where('overdue', false)->whereDate('due_date', '<', Carbon::now())
            ->orderBy('id')->limit(500)->pluck('id')->all();

        $n = $ids ? DB::table('invoices')->whereIn('id', $ids)->where('overdue', false)->update(['overdue' => true, 'updated_at' => now()]) : 0;

        return ['marked' => $n, 'truncated' => count($ids) === 500];
    }

    protected function expiredEstimates(): array
    {
        $skip = [Estimate::STATUS_ACCEPTED, Estimate::STATUS_REJECTED, Estimate::STATUS_EXPIRED];
        $ids = Estimate::whereNotIn('status', $skip)->whereDate('expiry_date', '<', Carbon::now())
            ->orderBy('id')->limit(500)->pluck('id')->all();

        $n = $ids ? DB::table('estimates')->whereIn('id', $ids)->whereNotIn('status', $skip)->update(['status' => Estimate::STATUS_EXPIRED, 'updated_at' => now()]) : 0;

        return ['marked' => $n, 'truncated' => count($ids) === 500];
    }

    // -- 6. housekeeping --------------------------------------------------------------------------

    protected function housekeeping(): array
    {
        $out = [];
        $stamp = date('Y-m-d H:i:s');

        foreach ([
            'idempotency_keys' => ['expires_at', $stamp],
            'webhook_inbox' => ['received_at', date('Y-m-d H:i:s', time() - 30 * 86400)],
        ] as $table => [$column, $before]) {
            try {
                $out[$table] = DB::table($table)->where($column, '<', $before)->limit(1000)->delete();
            } catch (\Throwable $e) {
                $out[$table] = 'n/a';
            }
        }

        return $out;
    }
}
