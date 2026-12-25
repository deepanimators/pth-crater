<?php

namespace Crater\Http\Middleware;

use Closure;
use Crater\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;

/** For trusted, secret-guarded system endpoints (/internal/cron/*): the work spans tenants, so RLS and the tenant scope are bypassed. */
class TenantBypass
{
    public function handle(Request $request, Closure $next)
    {
        return TenantContext::bypass(function () use ($request, $next) {
            return $next($request);
        });
    }
}
