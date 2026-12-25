<?php

namespace Crater\Http\Middleware;

use Closure;
use Crater\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;

/**
 * Publishes the (already authorised, see CompanyMiddleware) `company` header as the tenant context for the Eloquent scope and the
 * Postgres RLS session setting. Place it after `company`.
 */
class SetTenantContext
{
    public function handle(Request $request, Closure $next)
    {
        TenantContext::set($request->header('company'));

        return $next($request);
    }

    public function terminate($request, $response): void
    {
        TenantContext::clear();
    }
}
