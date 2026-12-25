<?php

namespace Crater\Http\Controllers\V1\Admin\Accounting;

use Crater\Http\Controllers\Controller;
use Crater\Models\CompanySetting;
use Crater\Support\Rbac\Rbac;
use Illuminate\Http\JsonResponse;

/**
 * Shared base for the accounting endpoints: module RBAC (owner always allowed), per-company feature flag, uniform errors.
 */
abstract class AccountingController extends Controller
{
    protected function companyId(): int
    {
        return (int) request()->header('company');
    }

    /** RBAC module this controller belongs to (config/rbac.php); the banking controllers override it. */
    protected function module(): string
    {
        return 'accounting';
    }

    /**
     * Granular RBAC: the owner always passes; others need <action>-<module> (action derived from the HTTP verb, or given).
     * Legacy: the read-only Auditor role (view-accounting) keeps its read access via config rbac.legacy_fallback.
     */
    protected function guard(?string $action = null): void
    {
        Rbac::authorize(request()->user(), $this->module(), $action ?? Rbac::actionFor(request()));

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
