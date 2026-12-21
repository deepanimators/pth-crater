<?php

namespace Tests\Unit\Modules;

use Crater\Support\Modules\JwksKeyProvider;
use Crater\Support\Modules\LicenceException;
use Crater\Support\Modules\LicenseVerifier;
use Crater\Support\Modules\MarketplaceClient;
use Crater\Support\Modules\MarketplaceSettings;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Optional JWKS key source + licence claims v2 (acct, per-entitlement exp, seats), v1 stays valid. */
class JwksClaimsV2Test extends TestCase
{
    protected $key;
    protected $url = 'https://tucnow.in/.well-known/jwks.json';
    protected $iid = '3f1c2d5e-9a47-4c0b-8e51-7b2c0d9f1a66';

    protected function setUp(): void
    {
        parent::setUp();

        $this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        config(['marketplace.url' => 'https://tucnow.in', 'marketplace.http.retries' => 0]);
        $this->app->forgetInstance(MarketplaceClient::class);
        $this->app->forgetInstance(MarketplaceSettings::class);
    }

    protected function jwk(string $kid, $key = null, array $extra = []): array
    {
        $rsa = openssl_pkey_get_details($key ?? $this->key)['rsa'];

        return array_merge(['kty' => 'RSA', 'kid' => $kid, 'alg' => 'RS256', 'use' => 'sig',
            'n' => LicenseVerifier::b64uEncode($rsa['n']), 'e' => LicenseVerifier::b64uEncode($rsa['e'])], $extra);
    }

    protected function jwt(array $claims = [], string $kid = 'jwks-kid', $key = null): string
    {
        $now = time();
        $claims = array_merge(['iss' => 'https://tucnow.in', 'aud' => 'tucbook-installation', 'sub' => $this->iid,
            'iat' => $now - 60, 'nbf' => $now - 60, 'exp' => $now + 86400, 'ent' => []], $claims);
        $h = LicenseVerifier::b64uEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $kid]));
        $p = LicenseVerifier::b64uEncode(json_encode($claims));
        openssl_sign("$h.$p", $sig, $key ?? $this->key, OPENSSL_ALGO_SHA256);

        return "$h.$p.".LicenseVerifier::b64uEncode($sig);
    }

    protected function verifier(array $static = [], ?string $url = null): LicenseVerifier
    {
        $provider = new JwksKeyProvider(app(MarketplaceClient::class), $url ?? $this->url);

        return new LicenseVerifier($static, 'https://tucnow.in', 'tucbook-installation', 300, $provider);
    }

    public function test_rsa_jwk_converts_to_the_same_public_key()
    {
        $keys = JwksKeyProvider::parse([$this->jwk('k1')]);
        $this->assertSame('RS256', $keys['k1']['alg']);

        $converted = openssl_pkey_get_details(openssl_pkey_get_public($keys['k1']['pem']));
        $this->assertSame(openssl_pkey_get_details($this->key)['rsa']['n'], $converted['rsa']['n']);
        $this->assertSame(2048, $converted['bits']);
    }

    public function test_only_rs256_signing_rsa_keys_of_sane_size_are_accepted()
    {
        $small = openssl_pkey_new(['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        $keys = JwksKeyProvider::parse([
            $this->jwk('ok'),
            $this->jwk('hs', null, ['alg' => 'HS256']),
            $this->jwk('enc', null, ['use' => 'enc']),
            $this->jwk('ec', null, ['kty' => 'EC']),
            $this->jwk('small', $small),
            ['kty' => 'RSA', 'n' => 'AQAB', 'e' => 'AQAB'],
        ]);

        $this->assertSame(['ok'], array_keys($keys));
    }

    public function test_verifier_fetches_unknown_kid_from_jwks_and_caches_it()
    {
        Http::fake([$this->url => Http::response(['keys' => [$this->jwk('jwks-kid')]], 200)]);
        $v = $this->verifier();

        $claims = $v->verify($this->jwt(), $this->iid);
        $this->assertSame('jwks-kid', $claims['_kid']);

        $v->verify($this->jwt(), $this->iid);
        Http::assertSentCount(1); // cached
    }

    public function test_static_keys_win_over_jwks_and_unknown_kids_still_fail()
    {
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        // JWKS tries to replace the pinned kid with another key: must be ignored
        Http::fake([$this->url => Http::response(['keys' => [$this->jwk('pinned', $other)]], 200)]);

        $static = ['pinned' => ['alg' => 'RS256', 'pem' => openssl_pkey_get_details($this->key)['key']]];
        $v = $this->verifier($static);

        $this->assertSame('pinned', $v->verify($this->jwt([], 'pinned'), $this->iid)['_kid']);
        Http::assertNothingSent();

        $this->expectException(LicenceException::class);
        $this->expectExceptionMessage('unknown_kid');
        $v->verify($this->jwt([], 'not-published'), $this->iid);
    }

    public function test_jwks_outage_falls_back_to_the_stale_copy_and_cools_down()
    {
        Http::fake([$this->url => Http::sequence()->push(['keys' => [$this->jwk('jwks-kid')]], 200)->push([], 500)]);
        $provider = new JwksKeyProvider(app(MarketplaceClient::class), $this->url);

        $this->assertArrayHasKey('jwks-kid', $provider->keys());

        \Illuminate\Support\Facades\Cache::forget('marketplace:jwks:fresh'); // TTL passed
        $this->assertArrayHasKey('jwks-kid', $provider->keys());            // 500 -> stale copy
        $provider->keys();                                                   // cooldown: no new request
        Http::assertSentCount(2);
    }

    public function test_jwks_is_off_by_default_and_refuses_foreign_hosts_and_http()
    {
        $this->assertFalse((new JwksKeyProvider(null, ''))->enabled());

        Http::fake();
        $client = app(MarketplaceClient::class);
        $this->assertSame('jwks_url_not_allowed', $client->jwks('https://evil.example/jwks.json')['error']);
        $this->assertSame('jwks_url_not_allowed', $client->jwks('http://tucnow.in/jwks.json')['error']);
        Http::assertNothingSent();
    }

    public function test_v1_claims_are_untouched_and_v2_claims_are_normalised()
    {
        $static = ['k' => ['alg' => 'RS256', 'pem' => openssl_pkey_get_details($this->key)['key']]];
        $v = $this->verifier($static);

        $v1 = $v->verify($this->jwt(['ent' => [['m' => 'accounting', 'st' => 'active', 'exp' => 5, 'lim' => ['companies' => 2], 'cmp' => ['*']]]], 'k'), $this->iid);
        $this->assertSame('accounting', $v1['ent'][0]['m']);
        $this->assertNull($v1['_acct']);
        $this->assertNull($v1['_seats']);

        $v2 = $v->verify($this->jwt([
            'aud' => ['tucbook-installation', 'other'], 'acct' => 'org_01J', 'seats' => ['purchased' => 10],
            'ent' => [
                ['module' => 'accounting', 'plan' => 'pro', 'status' => 'active', 'exp' => 1829376000, 'limits' => ['companies' => 3]],
                ['module' => 'banking', 'status' => 'trial', 'exp' => 1799049600],
            ],
            'future_claim' => ['ignored' => true],
        ], 'k'), $this->iid);

        $this->assertSame('org_01J', $v2['_acct']);
        $this->assertSame(10, $v2['_seats']);
        $this->assertSame('accounting', $v2['ent'][0]['m']);
        $this->assertSame('active', $v2['ent'][0]['st']);
        $this->assertSame(['companies' => 3], $v2['ent'][0]['lim']);
        $this->assertSame(1829376000, $v2['ent'][0]['exp']);   // per-entitlement exp preserved
        $this->assertSame('trial', $v2['ent'][1]['st']);
    }

    public function test_buy_url_carries_a_same_origin_return_url()
    {
        config(['app.url' => 'https://tucbook.pthapp.co.in']);
        $url = app(MarketplaceClient::class)->buyUrl('accounting');

        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('https://tucbook.pthapp.co.in/admin/modules/accounting?checkout=success', $q['return_url']);
        $this->assertStringContainsString('tucnow.in/catalog/accounting', $url);
    }
}
