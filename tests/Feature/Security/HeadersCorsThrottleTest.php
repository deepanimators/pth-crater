<?php

use Illuminate\Support\Facades\Cache;

test('security headers are present', function () {
    $r = $this->get('/api/v1/app/version');
    $r->assertHeader('X-Content-Type-Options', 'nosniff');
    $r->assertHeader('Referrer-Policy');
    $r->assertHeader('Permissions-Policy');
    $r->assertHeader('Content-Security-Policy', "frame-ancestors 'self'");
    expect($r->headers->get('Content-Security-Policy-Report-Only'))->toContain("default-src 'self'")->toContain('/api/v1/csp-report');
});

test('cors only allows configured origins', function () {
    $origin = rtrim(config('app.url'), '/');
    expect(config('cors.allowed_origins'))->not->toContain('*');

    $bad = $this->withHeaders(['Origin' => 'https://evil.example', 'Access-Control-Request-Method' => 'GET'])->options('/api/v1/app/version');
    expect($bad->headers->get('Access-Control-Allow-Origin'))->not->toBe('*')->not->toBe('https://evil.example');
});

test('login is throttled to 5 per minute then locked out', function () {
    Cache::flush();
    $last = null;
    for ($i = 0; $i < 7; $i++) {
        $last = $this->postJson('/api/v1/auth/login', ['username' => 'nobody@example.com', 'password' => 'x', 'device_name' => 't']);
    }
    $last->assertStatus(429);
    expect($last->headers->get('Retry-After'))->not->toBeNull();
});

test('csp report endpoint accepts reports', function () {
    $this->postJson('/api/v1/csp-report', ['csp-report' => ['blocked-uri' => 'x']])->assertNoContent();
});

test('security.txt is published', function () {
    $txt = file_get_contents(public_path('.well-known/security.txt'));
    expect($txt)->toContain('Contact:')->toContain('Expires:');
});
