<?php

namespace Modules\Privacy\Http\Controllers;

use Crater\Models\CompanySetting;
use Illuminate\Http\Request;
use Modules\Privacy\Models\PrivacyBreach;
use Modules\Privacy\Models\PrivacyRequest;
use Modules\Privacy\Models\RetentionPolicy;
use Modules\Privacy\Services\Clock;
use Modules\Privacy\Services\PrivacyAudit;
use Modules\Privacy\Services\RetentionService;

/** Company privacy settings (grievance officer, notice version, SLA), retention policies and the dashboard of running clocks. */
class SettingsController extends PrivacyController
{
    private const KEYS = ['privacy_grievance_officer_name', 'privacy_grievance_officer_email', 'privacy_notice_version', 'privacy_request_sla_days'];

    public function overview()
    {
        $this->guard('view');
        $company = $this->companyId();

        $open = PrivacyRequest::where('company_id', $company)->whereNotNull('reference')->whereIn('status', PrivacyRequest::OPEN)->get();
        $states = $open->map(function ($r) {
            return Clock::requestState($r)['state'];
        });
        $breaches = PrivacyBreach::where('company_id', $company)->where('status', '!=', 'closed')->get();

        return response()->json(['data' => [
            'requests_open' => $open->count(),
            'requests_overdue' => $states->filter(function ($s) {
                return $s === 'overdue';
            })->count(),
            'requests_due_soon' => $states->filter(function ($s) {
                return $s === 'due_soon';
            })->count(),
            'breaches_open' => $breaches->count(),
            'breaches_board_overdue' => $breaches->filter(function ($b) {
                return Clock::breachState($b)['state'] === 'overdue';
            })->count(),
            'request_sla_days' => Clock::requestSlaDays($company),
            'breach_notify_hours' => (int) config('privacy.breach_notify_hours'),
        ]]);
    }

    public function show()
    {
        $this->guard('view');

        return response()->json(['data' => CompanySetting::getSettings(self::KEYS, $this->companyId())]);
    }

    public function update(Request $request)
    {
        $this->guard('edit');
        $data = $request->validate([
            'privacy_grievance_officer_name' => 'nullable|string|max:190',
            'privacy_grievance_officer_email' => 'nullable|email|max:190',
            'privacy_notice_version' => 'nullable|string|max:40',
            'privacy_request_sla_days' => 'nullable|integer|min:1|max:365',
        ]);

        CompanySetting::setSettings(array_map(function ($v) {
            return $v === null ? '' : (string) $v;
        }, array_intersect_key($data, array_flip(self::KEYS))), $this->companyId());
        PrivacyAudit::log('privacy.settings', $this->companyId(), 'Company', $this->companyId(), 'Privacy settings updated', [], array_keys($data));

        return $this->show();
    }

    public function retentionIndex()
    {
        $this->guard('view');

        return response()->json(['data' => RetentionPolicy::where('company_id', $this->companyId())->orderBy('category')->get(), 'categories' => array_map(function ($c) {
            return ['label' => $c[0], 'can_anonymise' => $c[1]];
        }, RetentionService::CATEGORIES)]);
    }

    public function retentionSet(Request $request, string $category, RetentionService $service)
    {
        $this->guard('edit');
        $data = $request->validate([
            'retention_months' => 'required|integer|min:1|max:1200',
            'action' => 'nullable|string|max:12',
            'statutory_basis' => 'nullable|string|max:255',
            'enabled' => 'nullable|boolean',
        ]);

        return $this->attempt(function () use ($service, $category, $data) {
            $policy = $service->upsert($this->companyId(), $category, (int) $data['retention_months'], $data['action'] ?? 'review', $data['statutory_basis'] ?? null, (bool) ($data['enabled'] ?? true));

            return response()->json(['data' => $policy]);
        });
    }

    public function retentionDue(RetentionService $service)
    {
        $this->guard('view');

        return response()->json(['data' => $service->due($this->companyId())]);
    }
}
