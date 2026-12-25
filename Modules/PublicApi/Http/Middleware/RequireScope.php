<?php

namespace Modules\PublicApi\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\PublicApi\Support\ApiException;

/** Route middleware `public-api.scope:invoices:read`. */
class RequireScope
{
    public function handle(Request $request, Closure $next, string $scope)
    {
        $key = $request->attributes->get('api_key');

        if (! $key || ! $key->hasScope($scope)) {
            throw new ApiException(403, 'insufficient_scope', "This API key lacks the '{$scope}' scope.", ['required_scope' => $scope]);
        }

        return $next($request);
    }
}
