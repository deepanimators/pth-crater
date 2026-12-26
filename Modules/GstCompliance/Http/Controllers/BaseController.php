<?php

namespace Modules\GstCompliance\Http\Controllers;

use Crater\Http\Controllers\Controller;
use Crater\Services\Gst\GstContext;
use Crater\Support\Gst\Gstin;
use Crater\Support\Rbac\Rbac;
use Illuminate\Http\JsonResponse;
use Modules\GstCompliance\EInvoice\EInvoiceException;
use Modules\GstCompliance\Gsp\GspException;

/** RBAC `gst-compliance` (owner always passes), company-scoped, uniform JSON errors. The company is ALWAYS the `company` header, never a body field. */
abstract class BaseController extends Controller
{
    protected function companyId(): int
    {
        return (int) request()->header('company');
    }

    protected function guard(): void
    {
        Rbac::authorize(request()->user(), 'gst-compliance', Rbac::actionFor(request()));
    }

    /** A GSTIN given by the client must be one of the company's own GSTINs. */
    protected function ownGstin(?string $gstin): string
    {
        $ctx = GstContext::for($this->companyId(), $gstin);
        $g = $gstin ? Gstin::normalize($gstin) : $ctx->gstin;
        abort_if(! $g || ! in_array($g, $ctx->allGstins, true), 422, 'GSTIN is not configured for this company.');

        return $g;
    }

    protected function attempt(callable $fn)
    {
        try {
            return $fn();
        } catch (EInvoiceException $e) {
            return response()->json(['success' => false, 'error' => 'validation_failed', 'message' => $e->getMessage(), 'errors' => $e->errors], 422);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'error' => 'validation_failed', 'message' => $e->getMessage()], 422);
        } catch (GspException $e) {
            return response()->json(['success' => false, 'error' => 'gsp_'.$e->kind, 'message' => $e->getMessage()], $e->retryable() ? 503 : 422);
        }
    }

    protected function fail(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}
