<?php

namespace Tests\Unit;

use Tests\TestCase;

class SessionCookieDomainTest extends TestCase
{
    private function domainFor(string $host, string $sessionDomain = 'book.example.com', string $stateful = 'book.example.com,legacy.example.com')
    {
        $_SERVER['HTTP_HOST'] = $host;
        putenv('SESSION_DOMAIN='.$sessionDomain);
        putenv('SANCTUM_STATEFUL_DOMAINS='.$stateful);

        return (require base_path('config/session.php'))['domain'];
    }

    protected function tearDown(): void
    {
        putenv('SESSION_DOMAIN');
        putenv('SANCTUM_STATEFUL_DOMAINS');
        unset($_SERVER['HTTP_HOST']);
        parent::tearDown();
    }

    public function test_primary_host_keeps_the_configured_cookie_domain()
    {
        $this->assertSame('book.example.com', $this->domainFor('book.example.com'));
        $this->assertSame('book.example.com', $this->domainFor('app.book.example.com:443'));
    }

    public function test_another_known_host_gets_a_host_only_cookie()
    {
        $this->assertNull($this->domainFor('legacy.example.com'));
    }

    public function test_unknown_hosts_are_left_unchanged()
    {
        $this->assertSame('book.example.com', $this->domainFor('evil.example.net'));
    }
}
