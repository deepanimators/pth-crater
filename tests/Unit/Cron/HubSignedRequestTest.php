<?php

namespace Tests\Unit\Cron;

use Crater\Support\Cron\HubSignedRequest;
use Crater\Support\Modules\MarketplaceSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class HubSignedRequestTest extends TestCase
{
    const SECRET = 'install-secret-for-tests';
    const ID = 'ins_0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function settings(): MarketplaceSettings
    {
        $s = \Mockery::mock(MarketplaceSettings::class);
        $s->shouldReceive('installSecret')->andReturn(self::SECRET);
        $s->shouldReceive('installationId')->andReturn(self::ID);

        return $s;
    }

    private function signed(array $over = []): Request
    {
        $o = $over + ['ts' => time(), 'path' => '/internal/cron/run', 'host' => 'book.example.com', 'id' => self::ID, 'secret' => self::SECRET, 'version' => '2'];
        $body = '{"job":"run","source":"tucnow-hub"}';
        $sig = hash_hmac('sha256', implode("\n", ['v2', $o['ts'], 'POST', $o['host'], strtolower(self::ID), $o['path'], hash('sha256', $body)]), $o['secret']);
        $r = Request::create('https://book.example.com'.$o['path'], 'POST', [], [], [], ['HTTP_HOST' => 'book.example.com', 'CONTENT_TYPE' => 'application/json'], $body);
        $r->headers->add(['X-Timestamp' => (string) $o['ts'], 'X-Signature' => $sig, 'X-Signature-Version' => $o['version'], 'X-Installation-Id' => $o['id']]);

        return $r;
    }

    public function test_a_valid_hub_signature_is_accepted_once()
    {
        $r = $this->signed();
        $this->assertTrue(HubSignedRequest::valid($r, $this->settings()));
        $this->assertFalse(HubSignedRequest::valid($r, $this->settings()), 'replay is refused');
    }

    public function test_wrong_secret_stale_timestamp_wrong_installation_and_version_are_refused()
    {
        $this->assertFalse(HubSignedRequest::valid($this->signed(['secret' => 'other']), $this->settings()));
        $this->assertFalse(HubSignedRequest::valid($this->signed(['ts' => time() - 3600]), $this->settings()));
        $this->assertFalse(HubSignedRequest::valid($this->signed(['id' => 'ins_other']), $this->settings()));
        $this->assertFalse(HubSignedRequest::valid($this->signed(['version' => '1']), $this->settings()));
    }

    public function test_signature_is_bound_to_the_path_so_run_cannot_start_a_backup()
    {
        $r = $this->signed(['path' => '/internal/cron/run']);
        $backup = Request::create('https://book.example.com/internal/cron/backup', 'POST', [], [], [], ['HTTP_HOST' => 'book.example.com'], (string) $r->getContent());
        $backup->headers->add($r->headers->all());
        $this->assertFalse(HubSignedRequest::valid($backup, $this->settings()));
    }

    public function test_unregistered_installation_or_missing_headers_never_pass()
    {
        $s = \Mockery::mock(MarketplaceSettings::class);
        $s->shouldReceive('installSecret')->andReturn(null);
        $s->shouldReceive('installationId')->andReturn(null);
        $this->assertFalse(HubSignedRequest::valid($this->signed(), $s));
        $this->assertFalse(HubSignedRequest::valid(Request::create('/internal/cron/run', 'POST'), $this->settings()));
    }
}
