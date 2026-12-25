<?php

namespace Modules\PublicApi\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\PublicApi\Support\ErrorEnvelope;

/**
 * Wraps the kernel's `module:public-api` gate: its 402/403 bodies ({success:false,error:...}) are rewritten
 * into the public API error envelope so clients see exactly one error shape.
 */
class ModuleErrorEnvelope
{
    public function handle(Request $request, Closure $next, string $slug = 'public-api')
    {
        $response = $next($request);

        if ($response instanceof JsonResponse && in_array($response->getStatusCode(), [402, 403], true)) {
            $data = $response->getData(true);

            if (is_array($data) && ($data['success'] ?? null) === false && is_string($data['error'] ?? null)) {
                $details = array_filter(['module' => $data['module'] ?? null, 'reason' => $data['reason'] ?? null, 'buy_url' => $data['buy_url'] ?? null]);

                return ErrorEnvelope::make($request, $response->getStatusCode(), $data['error'], (string) ($data['message'] ?? 'Module unavailable.'), $details);
            }
        }

        return $response;
    }
}
