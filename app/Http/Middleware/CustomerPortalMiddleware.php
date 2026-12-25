<?php

namespace Crater\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CustomerPortalMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure(\Illuminate\Http\Request): (\Illuminate\Http\Response|\Illuminate\Http\RedirectResponse)  $next
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
     */
    public function handle(Request $request, Closure $next)
    {
        $user = Auth::guard('customer')->user();

        if (! $user->enable_portal) {
            Auth::guard('customer')->logout();

            return response('Unauthorized.', 401);
        }

        // the {company:slug} segment must be the authenticated customer's own company
        $company = $request->route('company');
        $companyId = $company instanceof \Crater\Models\Company
            ? $company->id
            : \Crater\Models\Company::where('slug', $company)->value('id');

        if ((int) $companyId !== (int) $user->company_id) {
            abort(404);
        }

        return $next($request);
    }
}
