<?php

namespace Crater\Http\Controllers\V1\Admin\Purchases;

use Crater\Http\Controllers\Controller;
use Crater\Services\Purchases\PurchaseException;
use Crater\Support\Rbac\Rbac;
use Illuminate\Http\JsonResponse;

/**
 * Shared base for purchases & payables endpoints: module RBAC (owner always allowed), uniform JSON errors.
 */
abstract class PurchasesController extends Controller
{
    protected function companyId(): int
    {
        return (int) request()->header('company');
    }

    /** Granular RBAC: the owner always passes; others need <action>-purchases (action derived from the HTTP verb, or given). */
    protected function guard(?string $action = null): void
    {
        Rbac::authorize(request()->user(), 'purchases', $action ?? Rbac::actionFor(request()));
    }

    protected function fail(string $message, string $error = 'validation_failed', int $status = 422): JsonResponse
    {
        return response()->json(['success' => false, 'error' => $error, 'message' => $message], $status);
    }

    /** run a write; PurchaseException -> 422 */
    protected function attempt(callable $callback)
    {
        try {
            return $callback();
        } catch (PurchaseException $e) {
            return $this->fail($e->getMessage(), 'purchase_rule');
        }
    }
}
