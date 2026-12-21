<?php

namespace Crater\Support\Modules;

use Illuminate\Support\Facades\Cache;

/**
 * Optional key source: the marketplace JWKS (MARKETPLACE_JWKS_URL, e.g. https://tucnow.in/.well-known/jwks.json).
 *
 * It only ever ADDS keys: a kid that is configured/shipped statically always wins, so a compromised or
 * misbehaving JWKS endpoint can never replace a pinned key. Only RSA/RS256 keys are accepted; the JWKS
 * is fetched over https from the marketplace host, cached (default 10 min, stale copy kept 24 h as a
 * fallback during Hub outages) and a failed fetch is not retried for 30 s (no hammering on 401 loops).
 */
class JwksKeyProvider
{
    protected $client;
    protected $url;

    public function __construct(?MarketplaceClient $client = null, ?string $url = null)
    {
        $this->client = $client;
        $this->url = $url ?? (string) config('marketplace.jwks_url');
    }

    public function enabled(): bool
    {
        return $this->url !== '';
    }

    /** @return array{alg:string,pem:string}|null */
    public function find(string $kid): ?array
    {
        if (! $this->enabled() || $kid === '') {
            return null;
        }

        $keys = $this->keys();

        return $keys[$kid] ?? null;
    }

    /** @return array<string,array{alg:string,pem:string}> */
    public function keys(): array
    {
        $fresh = Cache::get('marketplace:jwks:fresh');
        if (is_array($fresh)) {
            return $fresh;
        }

        $stale = Cache::get('marketplace:jwks:stale');

        if (Cache::get('marketplace:jwks:cooldown')) {
            return is_array($stale) ? $stale : [];
        }

        $client = $this->client ?: app(MarketplaceClient::class);
        $res = $client->jwks($this->url);

        if (! $res['ok'] || ! isset($res['data']['keys']) || ! is_array($res['data']['keys'])) {
            Cache::put('marketplace:jwks:cooldown', 1, 30);

            return is_array($stale) ? $stale : [];
        }

        $keys = self::parse($res['data']['keys']);
        Cache::put('marketplace:jwks:fresh', $keys, (int) config('marketplace.jwks_ttl', 600));
        Cache::put('marketplace:jwks:stale', $keys, 86400);

        return $keys;
    }

    /** @return array<string,array{alg:string,pem:string}> */
    public static function parse(array $jwks): array
    {
        $out = [];

        foreach ($jwks as $jwk) {
            if (! is_array($jwk) || ($jwk['kty'] ?? '') !== 'RSA' || empty($jwk['kid']) || empty($jwk['n']) || empty($jwk['e'])) {
                continue;
            }

            if (isset($jwk['alg']) && $jwk['alg'] !== 'RS256') {
                continue;
            }

            if (isset($jwk['use']) && $jwk['use'] !== 'sig') {
                continue;
            }

            $n = LicenseVerifier::b64uDecode((string) $jwk['n']);
            $e = LicenseVerifier::b64uDecode((string) $jwk['e']);

            if ($n === null || $e === null || strlen($n) < 256) { // >= 2048-bit moduli only
                continue;
            }

            $out[(string) $jwk['kid']] = ['alg' => 'RS256', 'pem' => self::rsaToPem($n, $e)];
        }

        return $out;
    }

    /** RSA public key (big-endian n, e) -> SubjectPublicKeyInfo PEM. */
    public static function rsaToPem(string $n, string $e): string
    {
        $int = function (string $b) {
            $b = ltrim($b, "\0");
            if ($b === '' || ord($b[0]) > 0x7f) {
                $b = "\0".$b;
            }

            return "\x02".self::len(strlen($b)).$b;
        };

        $rsaKey = "\x30".self::len(strlen($int($n).$int($e))).$int($n).$int($e);
        $algId = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
        $bitString = "\x03".self::len(strlen($rsaKey) + 1)."\0".$rsaKey;
        $spki = "\x30".self::len(strlen($algId.$bitString)).$algId.$bitString;

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    protected static function len(int $l): string
    {
        if ($l < 0x80) {
            return chr($l);
        }

        $bytes = ltrim(pack('N', $l), "\0");

        return chr(0x80 | strlen($bytes)).$bytes;
    }
}
