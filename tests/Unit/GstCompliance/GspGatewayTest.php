<?php

namespace Tests\Unit\GstCompliance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\GstCompliance\Gsp\Adapters\ClearTaxAdapter;
use Modules\GstCompliance\Gsp\Adapters\MastersIndiaAdapter;
use Modules\GstCompliance\Gsp\CredentialStore;
use Modules\GstCompliance\Gsp\GspClient;
use Modules\GstCompliance\Gsp\GspCredentials;
use Modules\GstCompliance\Gsp\GspErrorMapper;
use Modules\GstCompliance\Gsp\GspException;
use Modules\GstCompliance\Gsp\GspGateway;
use Modules\GstCompliance\Gsp\GspManager;
use Modules\GstCompliance\Gsp\GspSession;
use Modules\GstCompliance\Gsp\GspToken;

class GspGatewayTest extends GstComplianceTestCase
{
    private $gstin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gstin = $this->enableGsp();
    }

    private function gateway(): GspGateway
    {
        return app(GspGateway::class);
    }

    private function ping(): array
    {
        return $this->gateway()->call(1, $this->gstin, function (GspClient $c, GspSession $s) {
            return ['token' => $s->token->token, 'gstin' => $s->gstin()];
        });
    }

    public function test_token_is_cached_and_reused_until_it_nears_expiry()
    {
        $this->ping();
        $this->ping();
        $this->assertSame(1, $this->gsp->authCount, 'second call reuses the cached token');

        // 6 h token, refreshed when < 120 s are left
        $this->now += 21600 - 100;
        $r = $this->ping();
        $this->assertSame(2, $this->gsp->authCount);
        $this->assertSame('fake-token-2', $r['token']);
    }

    public function test_expired_token_error_refreshes_once_then_succeeds()
    {
        $this->ping();
        $this->gsp->script('getGstr2b', new GspException(GspException::AUTH, 'Invalid token', '1005'));
        $this->gsp->setGstr2b('122026', ['data' => []]);

        $this->gateway()->call(1, $this->gstin, function (GspClient $c, GspSession $s) {
            return $c->getGstr2b($s, '122026');
        });

        $this->assertSame(2, $this->gsp->authCount, 'one forced refresh');
        $this->assertSame(2, $this->gsp->callsTo('getGstr2b'));
    }

    public function test_persistent_auth_failure_does_not_loop()
    {
        $this->gsp->script('getGstr2b', new GspException(GspException::AUTH, 'x'), new GspException(GspException::AUTH, 'x'), new GspException(GspException::AUTH, 'x'));

        try {
            $this->gateway()->call(1, $this->gstin, function (GspClient $c, GspSession $s) {
                return $c->getGstr2b($s, '122026');
            });
            $this->fail('expected an exception');
        } catch (GspException $e) {
            $this->assertSame('auth', $e->kind);
        }
        $this->assertSame(2, $this->gsp->callsTo('getGstr2b'), 'initial call + exactly one retry after refresh');
    }

    public function test_transient_errors_are_retried_with_backoff_then_give_up()
    {
        $this->gsp->setGstr2b('122026', ['data' => ['ok' => 1]]);
        $this->gsp->script('getGstr2b', new GspException('transient', 'IRP down'), new GspException('rate_limit', 'slow', null, 3));

        $r = $this->gateway()->call(1, $this->gstin, function (GspClient $c, GspSession $s) {
            return $c->getGstr2b($s, '122026');
        });
        $this->assertSame(['data' => ['ok' => 1]], $r);
        $this->assertSame([300, 3000], $this->sleeps, 'config backoff, then Retry-After (3 s)');

        $this->sleeps = [];
        $this->gsp->script('getGstr2b', new GspException('transient', 'a'), new GspException('transient', 'b'), new GspException('transient', 'c'));
        try {
            $this->gateway()->call(1, $this->gstin, function (GspClient $c, GspSession $s) {
                return $c->getGstr2b($s, '122026');
            });
            $this->fail('expected exception');
        } catch (GspException $e) {
            $this->assertSame('transient', $e->kind);
        }
        $this->assertCount(2, $this->sleeps, 'inline_retries = 2');
    }

    public function test_validation_errors_are_not_retried()
    {
        $this->gsp->script('getGstr2b', new GspException('validation', 'bad'));
        try {
            $this->gateway()->call(1, $this->gstin, function (GspClient $c, GspSession $s) {
                return $c->getGstr2b($s, '122026');
            });
            $this->fail('expected exception');
        } catch (GspException $e) {
            $this->assertFalse($e->retryable());
        }
        $this->assertSame([], $this->sleeps);
        $this->assertSame(1, $this->gsp->callsTo('getGstr2b'));
    }

    public function test_missing_credentials_are_a_permanent_error()
    {
        $this->expectException(GspException::class);
        $this->expectExceptionMessage('No GSP credentials');
        $this->gateway()->call(1, '27AAAAA0000A1Z5', function () {
            return [];
        });
    }

    public function test_idempotency_key_returns_the_same_irn_and_other_key_for_same_document_is_duplicate()
    {
        $session = new GspSession(new GspCredentials(1, $this->gstin, 'fake', true, []), new GspToken('t', $this->now + 3600));
        $payload = ['DocDtls' => ['No' => 'INV-1', 'Typ' => 'INV', 'Dt' => '05/12/2026'], 'SellerDtls' => ['Gstin' => $this->gstin], 'ItemList' => [['HsnCd' => '8471']], 'ValDtls' => ['TotInvVal' => 10]];

        $a = $this->gsp->generateIrn($session, $payload, 'key-1');
        $b = $this->gsp->generateIrn($session, $payload, 'key-1');
        $this->assertSame($a['irn'], $b['irn']);
        $this->assertSame(hash('sha256', $this->gstin.'2026-27INVINV-1'), $a['irn']);

        try {
            $this->gsp->generateIrn($session, $payload, 'key-2');
            $this->fail('expected duplicate');
        } catch (GspException $e) {
            $this->assertSame('duplicate', $e->kind);
            $this->assertSame('2150', $e->vendorCode);
            $this->assertSame($a['irn'], $e->data['irn']);
        }
    }

    public function test_error_mapping_from_recorded_error_shapes()
    {
        foreach ($this->fixture('gsp_errors.json')['cases'] as $i => $case) {
            $e = GspErrorMapper::fromHttp($case['http'], $case['body'], $case['retry_after'] ?? null);
            $this->assertSame($case['kind'], $e->kind, 'case #'.$i.' http '.$case['http']);
            if (isset($case['expect_retry_after'])) {
                $this->assertSame($case['expect_retry_after'], $e->retryAfter);
            }
        }
        $this->assertTrue(GspErrorMapper::fromHttp(503, null)->retryable());
        $this->assertFalse(GspErrorMapper::fromHttp(400, null)->retryable());
        $this->assertSame('duplicate', GspErrorMapper::fromCode('2150', 'dup')->kind);
    }

    public function test_error_messages_are_truncated_and_single_line()
    {
        $e = GspErrorMapper::fromHttp(400, ['message' => str_repeat("line\n", 200)]);
        $this->assertLessThanOrEqual(300, mb_strlen($e->getMessage()));
        $this->assertStringNotContainsString("\n", $e->getMessage());
    }

    public function test_credentials_are_encrypted_at_rest_and_never_serialised()
    {
        $row = DB::table('gst_gsp_credentials')->first();
        $this->assertStringNotContainsString('S3cret-pw', $row->payload);
        $this->assertStringNotContainsString('api-user', $row->payload);

        $store = app(CredentialStore::class);
        $creds = $store->credentials(1, $this->gstin);
        $this->assertSame('S3cret-pw', $creds->secret('password'));

        $this->assertStringNotContainsString('S3cret-pw', json_encode($creds));
        $this->assertStringNotContainsString('S3cret-pw', print_r($creds, true));
        $this->assertStringNotContainsString('S3cret-pw', var_export($store->describe(1), true));
        $this->assertStringNotContainsString('cs-123', json_encode($store->describe(1)));
        $this->assertSame(['username', 'password', 'client_secret'], $store->describe(1)[0]['configured_keys']);

        // the cached token is encrypted too
        $this->ping();
        $tokenRow = DB::table('gst_gsp_credentials')->value('token');
        $this->assertStringNotContainsString('fake-token', $tokenRow);
        $this->assertStringNotContainsString('fake-token', print_r(new GspToken('fake-token-9', 1), true));
    }

    public function test_credentials_are_per_company()
    {
        $other = $this->enableGsp(2);
        $store = app(CredentialStore::class);
        $this->assertNull($store->credentials(2, $this->gstin), 'company 1 GSTIN is not visible under company 2');
        $this->assertNull($store->credentials(1, $other));
        $this->assertCount(1, $store->describe(2));
        $this->assertSame($other, $store->describe(2)[0]['gstin']);
    }

    public function test_real_adapters_are_inert_skeletons_and_never_touch_the_network()
    {
        $session = new GspSession(new GspCredentials(1, $this->gstin, 'cleartax', true, []), new GspToken('t', $this->now + 3600));

        foreach ([new ClearTaxAdapter(), new MastersIndiaAdapter()] as $adapter) {
            try {
                $adapter->generateIrn($session, [], 'k');
                $this->fail('adapter must refuse');
            } catch (GspException $e) {
                $this->assertSame('adapter_disabled', $e->vendorCode);
                $this->assertFalse($e->retryable());
            }
        }

        config(['gst_compliance.providers.cleartax.enabled' => true]);
        try {
            (new ClearTaxAdapter())->authenticate($session->credentials);
            $this->fail('adapter must refuse');
        } catch (GspException $e) {
            $this->assertSame('adapter_not_implemented', $e->vendorCode);
        }

        Http::assertNothingSent();
    }

    public function test_fake_provider_is_refused_outside_local_and_testing()
    {
        $manager = new GspManager();
        $this->assertInstanceOf(\Modules\GstCompliance\Gsp\Adapters\FakeGsp::class, $manager->client('fake'));

        $this->app['env'] = 'production';
        try {
            (new GspManager())->client('fake');
            $this->fail('fake must be refused in production');
        } catch (GspException $e) {
            $this->assertStringContainsString('only available', $e->getMessage());
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->expectException(GspException::class);
        (new GspManager())->client('nonsense');
    }
}
