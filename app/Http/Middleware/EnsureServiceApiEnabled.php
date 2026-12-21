<?php

namespace Crater\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Feature flag of the whole service API: off (default) => every /api/v1/service/* route is a plain 404. */
class EnsureServiceApiEnabled
{
    public function handle(Request $request, Closure $next)
    {
        if (! config('service_api.enabled')) {
            return response()->json(['error' => 'not_found', 'message' => 'Not found.'], 404);
        }

        return $next($request);
    }
}
