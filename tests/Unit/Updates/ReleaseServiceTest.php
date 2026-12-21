<?php

namespace Tests\Unit\Updates;

use Crater\Support\Modules\MarketplaceClient;
use Crater\Support\Modules\MarketplaceSettings;
use Crater\Support\Updates\AppVersion;
use Crater\Support\Updates\ReleaseService;
use Crater\Support\Updates\UpdatesGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * App updates come from the TUC Now marketplace: version compare, release normalisation / safety,
 * never-500 behaviour, in-place update guard. sqlite :memory:, Http faked — no network, no real DB.
 */
class ReleaseServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'));

        config([
            'marketplace.url' => 'https://tucnow.in',
            'marketplace.platform_version' => '1.0.0',
        ]);

        Schema::create('settings', function ($t) {
            $t->id();
            $t->string('option');
            $t->text('value')->nullable();
            $t->timestamps();
        });

        $this->app->forgetInstance(MarketplaceSettings::class);
        $this->app->forgetInstance(MarketplaceClient::class);
        $this->app->forgetInstance(ReleaseService::class);
    }

    protected function connect(): void
    {
        $s = app(MarketplaceSettings::class);
        $s->set('marketplace_installation_id', '3f1c2d5e-9a47-4c0b-8e51-7b2c0d9f1a66');
        $s->setInstallToken(str_repeat('t', 24));
    }

    protected function service(): ReleaseService
    {
        return app(ReleaseService::class);
    }

    public function test_version_file_is_the_source_of_truth()
    {
        $this->assertSame(trim(file_get_contents(base_path('VERSION'))), AppVersion::current());
        $this->assertTrue(AppVersion::valid(AppVersion::current()));
    }

    /** @dataProvider versions */
    public function test_semver_compare($a, $b, $expected)
    {
        $this->assertSame($expected, AppVersion::compare($a, $b));
    }

    public function versions(): array
    {
        return [
            ['6.1.0', '6.0.9', 1],
            ['6.0.9', '6.1.0', -1],
            ['6.1.0', '6.1.0', 0],
            ['v6.1.0', '6.1.0', 0],
            ['6.10.0', '6.9.0', 1],
            ['6.1.0-beta.1', '6.1.0', -1],
            ['6.1.0', '6.1.0-rc.1', 1],
            ['6.1.0-beta.2', '6.1.0-beta.10', -1],
            ['6.1.0-alpha', '6.1.0-beta', -1],
            ['6.1', '6.1.0', 0],
        ];
    }

    public function test_not_connected_is_a_friendly_non_error()
    {
        Http::fake();

        $r = $this->service()->check();

        $this->assertFalse($r['is_available']);
        $this->assertSame('connect_marketplace', $r['message']);
        $this->assertFalse($r['connected']);
        Http::assertNothingSent();
    }

    public function test_update_available_with_changelog_and_download()
    {
        $this->connect();
        Http::fake(['tucnow.in/api/v1/products/tuc-book/releases/latest*' => Http::response(['data' => [
            'version' => '99.0.0',
            'released_at' => '2026-12-21T10:00:00Z',
            'channel' => 'stable',
            'changelog_markdown' => "## New\n- Ledger\n\n<script>alert(1)</script> [x](javascript:alert(1))",
            'min_supported' => '6.0.0',
            'requires' => ['php' => '>=8.1'],
            'mandatory' => false,
            'download' => ['url' => 'https://r2.example/signed', 'sha256' => str_repeat('a', 64), 'size' => 1234],
            'deploy_notes' => '<b>run migrations</b>',
        ]], 200)]);

        $r = $this->service()->check();

        $this->assertTrue($r['is_available']);
        $this->assertSame('99.0.0', $r['version']['version']);
        $this->assertStringContainsString('<li>Ledger</li>', $r['version']['changelog_html']);
        $this->assertStringNotContainsString('<script', $r['version']['changelog_html']);
        $this->assertStringNotContainsString('javascript:', $r['version']['changelog_html']);
        $this->assertSame(str_repeat('a', 64), $r['version']['download']['sha256']);
        $this->assertSame('run migrations', $r['version']['deploy_notes']);

        Http::assertSent(function ($req) {
            return str_contains($req->url(), 'products/tuc-book/releases/latest')
                && str_contains($req->url(), 'channel=stable')
                && str_contains($req->url(), 'current='.AppVersion::current())
                && $req->hasHeader('Authorization');
        });
    }

    public function test_same_or_older_release_is_up_to_date()
    {
        $this->connect();
        Http::fake(['*' => Http::response(['data' => ['version' => AppVersion::current()]], 200)]);

        $r = $this->service()->check();

        $this->assertFalse($r['is_available']);
        $this->assertSame('up_to_date', $r['message']);
    }

    public function test_below_min_supported_makes_update_mandatory()
    {
        $this->connect();
        Http::fake(['*' => Http::response(['data' => ['version' => '99.0.0', 'min_supported' => '98.0.0', 'mandatory' => false]], 200)]);

        $this->assertTrue($this->service()->check()['version']['mandatory']);
    }

    public function test_unreachable_marketplace_never_throws()
    {
        $this->connect();
        Http::fake(['*' => Http::response('boom', 500)]);

        $r = $this->service()->check();

        $this->assertFalse($r['is_available']);
        $this->assertSame('marketplace_unreachable', $r['message']);
    }

    public function test_garbage_release_payload_is_ignored()
    {
        $this->connect();
        Http::fake(['*' => Http::response(['data' => ['version' => 'not-a-version']], 200)]);

        $this->assertFalse($this->service()->check()['is_available']);
    }

    public function test_insecure_download_urls_are_dropped_and_checksum_must_be_hex()
    {
        $n = ReleaseService::normalize([
            'version' => '9.9.9',
            'download' => ['url' => 'http://evil.example/x.zip', 'sha256' => 'zz'],
        ]);
        $this->assertNull($n['download']);

        $n = ReleaseService::normalize([
            'version' => '9.9.9',
            'download' => ['url' => 'https://ok.example/x.zip', 'sha256' => 'zz'],
        ]);
        $this->assertNull($n['download']['sha256']);
    }

    public function test_in_place_updates_are_off_unless_local_and_flagged()
    {
        $this->assertFalse(UpdatesGuard::inPlaceAllowed());
        $this->assertSame(410, UpdatesGuard::denied()->getStatusCode());
        $this->assertSame('updates_are_deployed', json_decode(UpdatesGuard::denied()->getContent())->error);
    }
}
