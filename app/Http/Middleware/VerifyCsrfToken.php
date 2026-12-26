<?php

namespace Crater\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken as Middleware;

class VerifyCsrfToken extends Middleware
{
    /**
     * Indicates whether the XSRF-TOKEN cookie should be set on the response.
     *
     * @var bool
     */
    protected $addHttpCookie = true;

    /**
     * The URIs that should be excluded from CSRF verification.
     *
     * @var array
     */
    protected $except = [
        'login',
        // Browsers POST CSP violation reports without a CSRF token (unauthenticated, throttled, always 204).
        'api/v1/csp-report',
        // Machine-to-machine scheduler triggers authenticate with CRON_SECRET / the hub X-Signature (POST is a supported
        // method); without this exclusion a POST answers 419 before the controller can check the credentials.
        'internal/cron/*',
    ];
}
