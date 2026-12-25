<?php

namespace Tests\Feature\SecurityExtra;

use Crater\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Request;
use ReflectionMethod;
use Tests\Unit\ModulesExtra\Support\PlatformTestCase;

/**
 * Browsers POST CSP violation reports without a CSRF token. From a Sanctum stateful origin the report
 * endpoint used to be rejected with 419, so it must be exempt from CSRF verification.
 *
 * Laravel skips CSRF verification entirely while running unit tests, so an HTTP-level test would pass
 * with or without the exemption; the exemption list is asserted directly instead.
 */
class CspReportTest extends PlatformTestCase
{
    protected function isExempt(string $method, string $uri): bool
    {
        $middleware = $this->app->make(VerifyCsrfToken::class);
        $check = new ReflectionMethod($middleware, 'inExceptArray');
        $check->setAccessible(true);

        return $check->invoke($middleware, Request::create($uri, $method));
    }

    public function test_csp_report_endpoint_is_exempt_from_csrf_verification()
    {
        $this->assertTrue($this->isExempt('POST', 'https://crmapp.pthapp.co.in/api/v1/csp-report'));
    }

    public function test_other_api_posts_are_still_csrf_protected()
    {
        $this->assertFalse($this->isExempt('POST', 'https://crmapp.pthapp.co.in/api/v1/invoices'));
        $this->assertFalse($this->isExempt('POST', 'https://crmapp.pthapp.co.in/api/v1/mfa/challenge'));
    }
}
