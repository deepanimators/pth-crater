<?php

namespace Crater\Services\Accounting;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Verifies the `Plaid-Verification` header of a Plaid webhook (https://plaid.com/docs/api/webhooks/webhook-verification/):
 * an ES256 JWT whose header `kid` names a Plaid JWK, whose `iat` is at most 5 minutes old and whose
 * `request_body_sha256` equals the SHA-256 of the raw request body. Fails CLOSED: anything unexpected is "invalid".
 *
 * The key comes from config `services.plaid.webhook_verification_key` (a JWK JSON or a PEM public key, pins the key),
 * otherwise it is fetched from Plaid (/webhook_verification_key/get) and cached per kid.
 */
class PlaidWebhookVerifier
{
    public const MAX_AGE = 300;

    public function verify(?string $jwt, string $body): bool
    {
        try {
            $parts = explode('.', (string) $jwt);
            if (count($parts) !== 3) {
                return false;
            }
            [$h, $p, $s] = $parts;
            $header = json_decode((string) $this->b64d($h), true);
            $claims = json_decode((string) $this->b64d($p), true);
            $sig = $this->b64d($s);
            if (! is_array($header) || ! is_array($claims) || $sig === false || ($header['alg'] ?? null) !== 'ES256' || empty($header['kid'])) {
                return false;
            }

            $pem = $this->publicKeyPem((string) $header['kid']);
            if (! $pem || strlen($sig) !== 64) {
                return false;
            }

            if (openssl_verify($h.'.'.$p, $this->rawToDer($sig), $pem, OPENSSL_ALGO_SHA256) !== 1) {
                return false;
            }

            $iat = (int) ($claims['iat'] ?? 0);
            if ($iat <= 0 || abs(time() - $iat) > self::MAX_AGE) {
                return false;
            }

            return isset($claims['request_body_sha256']) && hash_equals((string) $claims['request_body_sha256'], hash('sha256', $body));
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected function publicKeyPem(string $kid): ?string
    {
        $pinned = config('services.plaid.webhook_verification_key');
        if (is_string($pinned) && trim($pinned) !== '') {
            if (strpos($pinned, '-----BEGIN') !== false) {
                return $pinned;
            }
            $jwk = json_decode($pinned, true);

            return is_array($jwk) ? $this->jwkToPem($jwk) : null;
        }

        $jwk = Cache::remember('plaid.webhook_key.'.$kid, 3600, function () use ($kid) {
            $res = Http::timeout(10)->acceptJson()->post($this->baseUrl().'/webhook_verification_key/get', [
                'client_id' => config('services.plaid.client_id'),
                'secret' => config('services.plaid.secret'),
                'key_id' => $kid,
            ]);

            return $res->successful() ? $res->json('key') : null;
        });

        return is_array($jwk) ? $this->jwkToPem($jwk) : null;
    }

    protected function jwkToPem(array $jwk): ?string
    {
        if (($jwk['kty'] ?? '') !== 'EC' || ($jwk['crv'] ?? '') !== 'P-256') {
            return null;
        }
        $x = $this->b64d((string) ($jwk['x'] ?? ''));
        $y = $this->b64d((string) ($jwk['y'] ?? ''));
        if ($x === false || $y === false || strlen($x) !== 32 || strlen($y) !== 32) {
            return null;
        }
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').chr(4).$x.$y;

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    /** JWS ES256 signatures are R||S; OpenSSL wants an ASN.1 DER SEQUENCE of two INTEGERs. */
    protected function rawToDer(string $sig): string
    {
        $int = function (string $b) {
            $b = ltrim($b, "\x00");
            if ($b === '' || ord($b[0]) > 0x7f) {
                $b = "\x00".$b;
            }

            return "\x02".chr(strlen($b)).$b;
        };
        $body = $int(substr($sig, 0, 32)).$int(substr($sig, 32));

        return "\x30".chr(strlen($body)).$body;
    }

    protected function b64d(string $v)
    {
        return base64_decode(strtr($v, '-_', '+/'), true);
    }

    protected function baseUrl(): string
    {
        switch (config('services.plaid.env')) {
            case 'production':
                return 'https://production.plaid.com';
            case 'development':
                return 'https://development.plaid.com';
            default:
                return 'https://sandbox.plaid.com';
        }
    }
}
