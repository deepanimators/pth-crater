<?php

namespace Crater\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * A12: security headers. CSP runs Report-Only (flip SECURITY_CSP_ENFORCE=true once the report log is
 * clean); `frame-ancestors` is enforced separately because browsers ignore it in Report-Only.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        $h = $response->headers;

        $set = function (string $k, string $v) use ($h) {
            if (! $h->has($k)) {
                $h->set($k, $v);
            }
        };

        $set('X-Content-Type-Options', 'nosniff');
        $set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $set('X-Frame-Options', 'SAMEORIGIN');

        // HSTS only over HTTPS (Vercel terminates TLS; TrustProxies makes isSecure() true) and never in local/testing.
        if (config('security.headers.hsts_max_age') > 0 && $request->isSecure() && ! app()->environment(['local', 'testing'])) {
            $set('Strict-Transport-Security', 'max-age='.(int) config('security.headers.hsts_max_age')
                .(config('security.headers.hsts_subdomains') ? '; includeSubDomains' : ''));
        }

        $policy = implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'unsafe-inline' 'unsafe-eval'",
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com",
            "img-src 'self' data: blob: https:",
            "font-src 'self' data: https://fonts.gstatic.com",
            "connect-src 'self' https:",
            "frame-src 'self' blob: data:",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
        ]);

        if (config('security.headers.csp_enforce')) {
            $set('Content-Security-Policy', $policy."; frame-ancestors 'self'");
        } else {
            $set('Content-Security-Policy', "frame-ancestors 'self'");
            $set('Content-Security-Policy-Report-Only', $policy.'; report-uri /api/v1/csp-report');
        }

        return $response;
    }
}
