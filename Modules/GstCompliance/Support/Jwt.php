<?php

namespace Modules\GstCompliance\Support;

/**
 * Minimal JWT helper for the IRP signed invoice / signed QR (RS256). decode() never trusts the payload unless verify() succeeds
 * with the NIC public key / certificate supplied by the owner (config / setting; the key is public, not a secret).
 */
class Jwt
{
    public static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    public static function unb64(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/'), true);
    }

    public static function sign(array $payload, ?string $privatePem = null): string
    {
        $head = self::b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $body = self::b64(json_encode($payload));
        $sig = 'unsigned-test-marker';
        if ($privatePem) {
            openssl_sign($head.'.'.$body, $raw, $privatePem, OPENSSL_ALGO_SHA256);
            $sig = self::b64($raw);
        }

        return $head.'.'.$body.'.'.$sig;
    }

    /** @return array|null the payload (decoded JSON), null when malformed. NOT a trust decision. */
    public static function payload(string $jwt): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        $json = json_decode(self::unb64($parts[1]), true);

        return is_array($json) ? $json : null;
    }

    public static function verify(string $jwt, string $publicPemOrCert): bool
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return false;
        }
        $header = json_decode(self::unb64($parts[0]), true);
        if (($header['alg'] ?? null) !== 'RS256') {
            return false;
        }
        $key = openssl_pkey_get_public($publicPemOrCert);
        if (! $key) {
            return false;
        }

        return openssl_verify($parts[0].'.'.$parts[1], self::unb64($parts[2]), $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /** QR content (the JSON string inside `data`) of a signed QR JWT. */
    public static function qrData(string $jwt): ?array
    {
        $p = self::payload($jwt);
        $data = $p['data'] ?? null;
        $decoded = is_string($data) ? json_decode($data, true) : (is_array($data) ? $data : null);

        return is_array($decoded) ? $decoded : null;
    }
}
