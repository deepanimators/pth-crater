<?php

namespace Crater\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class CompanyMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        if (Schema::hasTable('user_company')) {
            $user = $request->user();

            if (! $request->header('company')) {
                $first = $user->companies()->first();

                if (! $first) {
                    abort(403, 'No company access.');
                }

                $request->headers->set('company', $first->id);
            } elseif (! $user->hasCompany($request->header('company'))) {
                abort(403, 'You do not have access to this company.');
            }
        }

        return $next($request);
    }
}
