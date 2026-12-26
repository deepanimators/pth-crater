<?php

namespace Crater\Http\Controllers\V1\Admin\Settings;

use Crater\Http\Controllers\Controller;
use Crater\Http\Requests\UpdateSettingsRequest;
use Crater\Models\Company;
use Crater\Models\CompanySetting;
use Crater\Models\CustomField;
use Crater\Services\Accounting\PeriodLock;
use Illuminate\Support\Arr;

class UpdateCompanySettingsController extends Controller
{
    /**
     * Handle the incoming request.
     *
     * @param  \Illuminate\Http\UpdateSettingsRequest  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function __invoke(UpdateSettingsRequest $request)
    {
        $company = Company::find($request->header('company'));
        $this->authorize('manage company', $company);

        $data = $request->settings;

        if (! is_array($data)) {
            return response()->json(['success' => false, 'error' => 'invalid_settings', 'message' => 'settings must be an object'], 422);
        }

        // allow-list: only known company preference keys are stored (no marketplace_* / arbitrary names)
        $rejected = array_values(array_filter(array_keys($data), fn ($key) => ! $this->isAllowedKey((string) $key)));

        if ($rejected) {
            return response()->json([
                'success' => false,
                'error' => 'setting_not_allowed',
                'message' => 'These settings cannot be changed here: '.implode(', ', $rejected),
            ], 422);
        }

        // the hard accounting lock is raise-only: the tenant owner can never lower or clear it through this API
        if (Arr::exists($data, PeriodLock::HARD_SETTING)) {
            $new = substr(trim((string) $data[PeriodLock::HARD_SETTING]), 0, 10);
            $current = substr(trim((string) CompanySetting::getSetting(PeriodLock::HARD_SETTING, $company->id)), 0, 10);

            if (($new !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $new)) || ($current !== '' && $new < $current)) {
                return response()->json([
                    'success' => false,
                    'error' => 'hard_lock_cannot_be_lowered',
                    'message' => 'The hard accounting lock date can only be moved forward.',
                ], 422);
            }
        }

        if (
            Arr::exists($data, 'currency') &&
            (CompanySetting::getSetting('currency', $company->id) !== $data['currency']) &&
            $company->hasTransactions()
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot update company currency after transactions are created.'
            ]);
        }

        CompanySetting::setSettings($data, $request->header('company'));

        if (Arr::exists($data, 'gst_numbers')) {
            CustomField::syncGstNumbers($company->id);
        }

        return response()->json([
            'success' => true,
        ]);
    }

    private function isAllowedKey(string $key): bool
    {
        if (! preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key)) {
            return false;
        }

        if (\Crater\Support\Modules\MarketplaceSettings::isReserved($key)) {
            return false;
        }

        foreach (config('company_settings.reserved_prefixes', []) as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return false;
            }
        }

        if (in_array($key, config('company_settings.keys', []), true)) {
            return true;
        }

        foreach (config('company_settings.prefixes', []) as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
