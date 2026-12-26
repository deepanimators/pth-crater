<?php

namespace Tests\Unit\Observability;

use Crater\Exceptions\Handler;
use Sentry\Laravel\ServiceProvider;
use Tests\TestCase;

class SentryWiringTest extends TestCase
{
    public function test_provider_binds_a_hub_and_never_sends_pii_by_default()
    {
        config(['sentry.dsn' => 'https://key@o0.invalid.example/1']);
        $this->app->register(ServiceProvider::class);

        $this->assertTrue($this->app->bound('sentry'));
        $this->assertNotNull($this->app->make('sentry')->getClient());
        $this->assertFalse((bool) config('sentry.send_default_pii'));
    }

    public function test_handler_without_a_dsn_is_a_silent_no_op()
    {
        config(['services.sentry.dsn' => null]);

        (new Handler($this->app))->report(new \RuntimeException('boom'));

        $this->assertTrue(true);
    }

    public function test_handler_with_a_dsn_never_throws_into_the_request()
    {
        config(['services.sentry.dsn' => 'https://key@o0.invalid.example/1', 'sentry.dsn' => 'https://key@o0.invalid.example/1']);
        $this->app->register(ServiceProvider::class);

        (new Handler($this->app))->report(new \RuntimeException('boom'));

        $this->assertTrue(true);
    }
}
