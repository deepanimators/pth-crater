<?php

namespace Crater\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PdfMiddleware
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
        $document = $request->route('invoice') ?? $request->route('estimate') ?? $request->route('payment');

        if ($user = Auth::guard('web')->user() ?? Auth::guard('sanctum')->user()) {
            // tenant isolation: knowing a document hash is not enough, the user must belong to the owning company
            if (! $document instanceof Model || $user->hasCompany($document->company_id)) {
                return $next($request);
            }

            abort(404);
        }

        if ($customer = Auth::guard('customer')->user()) {
            // a portal customer may only open their own documents
            if (! $document instanceof Model
                || ((int) $document->customer_id === (int) $customer->id && (int) $document->company_id === (int) $customer->company_id)) {
                return $next($request);
            }

            abort(404);
        }

        return redirect('/login');
    }
}
