<?php

namespace Crater\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** php artisan book:api-audit:prune [--days=N] — retention for service_api_audit (default config service_api.audit_retention_days). No cron on Vercel: run from an external trigger. */
class ServiceApiAuditPrune extends Command
{
    protected $signature = 'book:api-audit:prune {--days= : keep this many days (default: SERVICE_API_AUDIT_RETENTION_DAYS, 90)}';

    protected $description = 'Delete old service API audit rows';

    public function handle()
    {
        $days = max(1, (int) ($this->option('days') ?: config('service_api.audit_retention_days')));
        $total = 0;

        // bounded batches so the delete never holds a long lock
        do {
            $ids = DB::table('service_api_audit')->where('created_at', '<', now()->subDays($days))->limit(5000)->pluck('id');
            $n = $ids->isEmpty() ? 0 : DB::table('service_api_audit')->whereIn('id', $ids)->delete();
            $total += $n;
        } while ($n > 0);

        $this->info("Pruned {$total} audit rows older than {$days} days.");

        return 0;
    }
}
