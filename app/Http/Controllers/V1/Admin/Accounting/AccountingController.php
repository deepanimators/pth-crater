<?php

namespace Crater\Http\Controllers\V1\Admin\Accounting;

use Crater\Http\Controllers\Controller;
use Crater\Models\CompanySetting;
use Illuminate\Http\JsonResponse;

/**
 * Shared base for the accounting endpoints: owner-only, per-company feature flag, uniform errors.
 */
abstract class AccountingController extends Controller
{
    protected function companyId(): int
    {
        return (int) request()->header('company');
    }

    protected function guard(): void
    {
        // B12: the read-only Auditor role (ability view-accounting) may use the safe (read) endpoints; everything else is owner only
        if (! (request()->isMethodSafe() && \Illuminate\Support\Facades\Gate::allows('view accounting'))) {
            $this->authorize('manage accounting');
        }

        if (CompanySetting::getSetting('accounting_enabled', $this->companyId()) === 'NO') {
            abort(response()->json([
                'success' => false,
                'error' => 'accounting_disabled',
                'message' => 'Accounting is turned off for this company.',
            ], 403));
        }
    }

    protected function fail(string $message, string $error = 'validation_failed', int $status = 422): JsonResponse
    {
        return response()->json(['success' => false, 'error' => $error, 'message' => $message], $status);
    }
}
