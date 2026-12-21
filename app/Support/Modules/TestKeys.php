<?php

namespace Crater\Support\Modules;

/**
 * Throwaway signing keys for TESTING the module/licence flow (see docs/modules/07-testing-modules-locally.md).
 *
 * A verification key whose kid starts with {@see PREFIX} is only honoured when test mode is on, and in
 * production only when MARKETPLACE_ALLOW_TEST_KEYS_IN_PRODUCTION=true is ALSO set. The real production public
 * key slot (MARKETPLACE_PUBLIC_KEY / config shipped keys) is never touched or replaced by this.
 */
class TestKeys
{
    public const PREFIX = 'tucnow-test';

    public const KID = 'tucnow-test-1';

    public static function enabled(bool $testMode, bool $production, bool $allowInProduction): bool
    {
        return $testMode && (! $production || $allowInProduction);
    }

    public static function isTestKid($kid): bool
    {
        return is_string($kid) && strpos($kid, self::PREFIX) === 0;
    }

    /** Drops test kids unless enabled. */
    public static function filter(array $keys, bool $enabled): array
    {
        if ($enabled) {
            return $keys;
        }

        return array_filter($keys, function ($kid) {
            return ! self::isTestKid($kid);
        }, ARRAY_FILTER_USE_KEY);
    }

    /** @return resource|\OpenSSLAsymmetricKey|null private test key from env (path or base64 PEM) */
    public static function privateKey()
    {
        $path = getenv('MARKETPLACE_TEST_PRIVATE_KEY_PATH') ?: ($_ENV['MARKETPLACE_TEST_PRIVATE_KEY_PATH'] ?? null);
        $b64 = getenv('MARKETPLACE_TEST_PRIVATE_KEY') ?: ($_ENV['MARKETPLACE_TEST_PRIVATE_KEY'] ?? null);
        $pem = null;

        if ($path && is_readable($path)) {
            $pem = file_get_contents($path);
        } elseif ($b64) {
            $pem = base64_decode($b64, true) ?: null;
        }

        if (! $pem) {
            return null;
        }

        $key = @openssl_pkey_get_private($pem);

        return $key ?: null;
    }
}
