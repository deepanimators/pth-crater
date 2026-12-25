<?php

namespace Modules\Privacy\Services;

use Illuminate\Support\Facades\DB;
use Modules\Privacy\Models\RetentionPolicy;

/**
 * Retention policy settings plus a read-only "what is past its retention" report. Nothing is deleted or anonymised here: the report
 * tells the operator what to review (customers: through an ERASURE request). Audit logs and ledger rows are immutable and are only
 * reported, never touched.
 */
class RetentionService
{
    /** category => [label, whether the action may be `anonymise`] */
    public const CATEGORIES = [
        'customers_inactive' => ['Customers with no activity (invoices, estimates, payments)', true],
        'audit_logs' => ['Audit log rows (append-only; reported only)', false],
        'consent_log' => ['Withdrawn consent lines (review)', false],
    ];

    public function upsert(int $companyId, string $category, int $months, string $action, ?string $basis, bool $enabled): RetentionPolicy
    {
        if (! isset(self::CATEGORIES[$category])) {
            throw new PrivacyException('category must be one of '.implode(', ', array_keys(self::CATEGORIES)));
        }
        if ($months < 1 || $months > 1200) {
            throw new PrivacyException('retention_months must be between 1 and 1200.');
        }
        if (! in_array($action, ['review', 'anonymise'], true) || ($action === 'anonymise' && ! self::CATEGORIES[$category][1])) {
            throw new PrivacyException('This category supports the action: '.(self::CATEGORIES[$category][1] ? 'review or anonymise' : 'review only').'.');
        }

        $policy = RetentionPolicy::updateOrCreate(
            ['company_id' => $companyId, 'category' => $category],
            ['retention_months' => $months, 'action' => $action, 'statutory_basis' => $basis, 'enabled' => $enabled]
        );

        PrivacyAudit::log('privacy.retention.set', $companyId, 'RetentionPolicy', $policy->id, 'Retention '.$category.' '.$months.' months', ['category' => $category, 'months' => $months, 'action' => $action]);

        return $policy;
    }

    /** @return array<int,array{category:string,retention_months:int,action:string,cutoff:string,count:int,sample_ids:array}> */
    public function due(int $companyId, $now = null): array
    {
        $now = $now ? \Carbon\Carbon::parse($now) : now();
        $report = [];

        foreach (RetentionPolicy::where('company_id', $companyId)->where('enabled', true)->orderBy('category')->get() as $policy) {
            $cutoff = $now->copy()->subMonthsNoOverflow($policy->retention_months);
            $ids = $this->idsBefore($companyId, $policy->category, $cutoff);

            $report[] = [
                'category' => $policy->category,
                'retention_months' => $policy->retention_months,
                'action' => $policy->action,
                'cutoff' => $cutoff->toDateString(),
                'count' => count($ids),
                'sample_ids' => array_slice($ids, 0, 50),
            ];
        }

        return $report;
    }

    /** @return int[] */
    private function idsBefore(int $companyId, string $category, $cutoff): array
    {
        $cut = $cutoff->toDateTimeString();

        if ($category === 'audit_logs') {
            return DB::table('audit_logs')->where('company_id', $companyId)->where('created_at', '<', $cut)->limit(1000)->pluck('id')->all();
        }

        if ($category === 'consent_log') {
            return DB::table('privacy_consents')->where('company_id', $companyId)->where('action', 'withdrawn')->where('recorded_at', '<', $cut)->limit(1000)->pluck('id')->all();
        }

        // customers_inactive: created before the cutoff, not anonymised, no document of any kind since the cutoff
        $since = function ($table, $column) use ($companyId, $cut) {
            return DB::table($table)->select('customer_id')->where('company_id', $companyId)->where($column, '>=', $cut);
        };

        return DB::table('customers')->where('company_id', $companyId)->whereNull('anonymised_at')->where('created_at', '<', $cut)
            ->whereNotIn('id', $since('invoices', 'created_at'))
            ->whereNotIn('id', $since('estimates', 'created_at'))
            ->whereNotIn('id', $since('payments', 'created_at'))
            ->orderBy('id')->limit(1000)->pluck('id')->all();
    }
}
