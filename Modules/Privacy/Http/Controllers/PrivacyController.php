<?php

namespace Modules\Privacy\Http\Controllers;

use Crater\Http\Controllers\Controller;
use Crater\Support\Rbac\Rbac;
use Illuminate\Http\JsonResponse;
use Modules\Privacy\Services\PrivacyException;

/** Shared base: company id from the (already authorised) header, module RBAC (owner always allowed), uniform JSON errors. */
abstract class PrivacyController extends Controller
{
    protected function companyId(): int
    {
        return (int) request()->header('company');
    }

    /** actions: view | create | edit | approve | export (config/rbac.php, module `privacy`) */
    protected function guard(string $action): void
    {
        Rbac::authorize(request()->user(), 'privacy', $action);
    }

    protected function fail(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['success' => false, 'error' => 'privacy_rule', 'message' => $message], $status);
    }

    /** run a workflow step; a PrivacyException becomes 422 (404 for an unknown subject) */
    protected function attempt(callable $callback)
    {
        try {
            return $callback();
        } catch (PrivacyException $e) {
            return $this->fail($e->getMessage(), $e->status);
        }
    }

    protected function userId(): ?int
    {
        return request()->user() ? (int) request()->user()->id : null;
    }

    protected function paginated($query, $default = 25)
    {
        return $query->paginate(min(100, max(1, (int) request('limit', $default))));
    }
}
