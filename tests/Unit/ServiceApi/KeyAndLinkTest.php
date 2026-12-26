<?php

namespace Tests\Unit\ServiceApi;

use Crater\Models\ServiceApiKey;
use Crater\Services\ServiceApi\ExternalRefGuard;
use Crater\Services\ServiceApi\KeyManager;
use Crater\Services\ServiceApi\PdfLinks;
use Tests\TestCase;

/** Key format/verification and signed-link primitives (no database). */
class KeyAndLinkTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['service_api.pdf_link.secret' => 'unit-test-secret-one', 'service_api.pdf_link.previous_secret' => null, 'service_api.pdf_link.max_ttl' => 86400]);
    }

    public function test_key_format_parses_and_wrong_formats_do_not()
    {
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $parsed = KeyManager::parse('tbk_live_ab12cd34_'.$secret);
        $this->assertSame(['prefix' => 'ab12cd34', 'secret' => $secret], $parsed);

        foreach ([null, '', 'Bearer x', 'tbk_test_ab12cd34_'.$secret, 'tbk_live_AB12CD34_'.$secret, 'tbk_live_ab12cd3_'.$secret, 'tbk_live_ab12cd34_short', 'tbk_live_ab12cd34'.$secret] as $bad) {
            $this->assertNull(KeyManager::parse($bad), (string) $bad);
        }
    }

    public function test_only_the_hash_matches_in_constant_time_helper()
    {
        $key = new ServiceApiKey(['key_hash' => hash('sha256', 'the-secret-value')]);
        $this->assertTrue(KeyManager::matches($key, 'the-secret-value'));
        $this->assertFalse(KeyManager::matches($key, 'the-secret-valuE'));
        $this->assertFalse(KeyManager::matches($key, ''));
    }

    public function test_signed_link_roundtrip_tamper_and_expiry()
    {
        $link = PdfLinks::issue('invoice', 42, 7, 900);
        parse_str(parse_url($link['url'], PHP_URL_QUERY), $q);

        $this->assertSame('ok', PdfLinks::verify('invoice', 42, 7, $q['expires'], $q['sig']));
        $this->assertStringContainsString('/api/v1/service/pdf/invoice/42', $link['url']);

        // any change of document, kind, company, expiry or signature invalidates it
        $this->assertSame('invalid', PdfLinks::verify('invoice', 43, 7, $q['expires'], $q['sig']));
        $this->assertSame('invalid', PdfLinks::verify('credit-note', 42, 7, $q['expires'], $q['sig']));
        $this->assertSame('invalid', PdfLinks::verify('invoice', 42, 8, $q['expires'], $q['sig']));
        $this->assertSame('invalid', PdfLinks::verify('invoice', 42, 7, $q['expires'] + 1, $q['sig']));
        $this->assertSame('invalid', PdfLinks::verify('invoice', 42, 7, $q['expires'], substr($q['sig'], 0, -2).'xx'));
        $this->assertSame('invalid', PdfLinks::verify('invoice', 42, 7, $q['expires'], ''));
        $this->assertSame('invalid', PdfLinks::verify('invoice', 42, 7, 'abc', $q['sig']));

        // expired link signed correctly
        $past = time() - 10;
        $sig = (new \ReflectionMethod(PdfLinks::class, 'signature'));
        $sig->setAccessible(true);
        $secrets = new \ReflectionMethod(PdfLinks::class, 'secrets');
        $secrets->setAccessible(true);
        $expiredSig = $sig->invoke(null, $secrets->invoke(null)[0], 7, 'invoice', 42, $past);
        $this->assertSame('expired', PdfLinks::verify('invoice', 42, 7, $past, $expiredSig));
    }

    public function test_ttl_is_capped_and_overlong_signatures_are_rejected()
    {
        $link = PdfLinks::issue('invoice', 1, 1, 10 * 86400);
        $this->assertLessThanOrEqual(time() + 86400 + 2, strtotime($link['expires_at']));

        // a validly signed but far-future link (signed outside this API) is still refused
        $far = time() + 30 * 86400;
        $sig = new \ReflectionMethod(PdfLinks::class, 'signature');
        $sig->setAccessible(true);
        $secrets = new \ReflectionMethod(PdfLinks::class, 'secrets');
        $secrets->setAccessible(true);
        $this->assertSame('invalid', PdfLinks::verify('invoice', 1, 1, $far, $sig->invoke(null, $secrets->invoke(null)[0], 1, 'invoice', 1, $far)));
    }

    public function test_rotating_the_signing_secret_revokes_links_but_previous_secret_gives_an_overlap()
    {
        $link = PdfLinks::issue('invoice', 5, 3, 600);
        parse_str(parse_url($link['url'], PHP_URL_QUERY), $q);
        $this->assertSame('ok', PdfLinks::verify('invoice', 5, 3, $q['expires'], $q['sig']));

        config(['service_api.pdf_link.secret' => 'unit-test-secret-two']);
        $this->assertSame('invalid', PdfLinks::verify('invoice', 5, 3, $q['expires'], $q['sig']));

        config(['service_api.pdf_link.previous_secret' => 'unit-test-secret-one']);
        $this->assertSame('ok', PdfLinks::verify('invoice', 5, 3, $q['expires'], $q['sig']));
    }

    public function test_request_fingerprint_ignores_key_order_but_not_values()
    {
        $a = ExternalRefGuard::hash('invoice', ['b' => 1, 'a' => ['y' => 2, 'x' => 1], 'items' => [['n' => 'a'], ['n' => 'b']]]);
        $b = ExternalRefGuard::hash('invoice', ['items' => [['n' => 'a'], ['n' => 'b']], 'a' => ['x' => 1, 'y' => 2], 'b' => 1]);
        $c = ExternalRefGuard::hash('invoice', ['items' => [['n' => 'b'], ['n' => 'a']], 'a' => ['x' => 1, 'y' => 2], 'b' => 1]);
        $this->assertSame($a, $b);
        $this->assertNotSame($a, $c, 'list order is significant');
        $this->assertNotSame($a, ExternalRefGuard::hash('credit_note', ['b' => 1, 'a' => ['y' => 2, 'x' => 1], 'items' => [['n' => 'a'], ['n' => 'b']]]));
    }
}
