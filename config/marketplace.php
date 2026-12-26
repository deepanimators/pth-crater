<?php

/*
|--------------------------------------------------------------------------
| TUC Book ⇄ TUC Now marketplace (module licensing)
|--------------------------------------------------------------------------
| See docs/modules/02-module-architecture-design.md and 05-kernel-implementation.md.
| Nothing here is secret: the signing PUBLIC keys are meant to be shipped with the platform.
*/

$parseKeys = function () {
    $keys = [];

    // Single key via env (PEM, "\n" escapes allowed so it fits in a Vercel env var).
    $pem = env('MARKETPLACE_PUBLIC_KEY');
    if ($pem) {
        $keys[env('MARKETPLACE_PUBLIC_KEY_ID', 'tn-default')] = [
            'alg' => 'RS256',
            'pem' => str_replace('\n', "\n", $pem),
        ];
    }

    // Key set via env JSON: {"kid":{"alg":"RS256","pem":"-----BEGIN PUBLIC KEY-----\n..."}, ...}
    $json = env('MARKETPLACE_PUBLIC_KEYS');
    if ($json) {
        $decoded = json_decode($json, true);
        if (is_array($decoded)) {
            foreach ($decoded as $kid => $key) {
                if (is_array($key) && ! empty($key['pem'])) {
                    $keys[$kid] = [
                        'alg' => $key['alg'] ?? 'RS256',
                        'pem' => str_replace('\n', "\n", $key['pem']),
                    ];
                }
            }
        }
    }

    // Keys shipped with a platform release go here (add the new kid BEFORE the marketplace starts
    // signing with it; keep the old kid for >= 60 days).
    $shipped = [
        // 'tn-2026-12' => ['alg' => 'RS256', 'pem' => "-----BEGIN PUBLIC KEY-----\n...\n-----END PUBLIC KEY-----"],
    ];

    // Throwaway TEST keys (kid prefix `tucnow-test`) are dropped unless test mode is on, and in production
    // unless MARKETPLACE_ALLOW_TEST_KEYS_IN_PRODUCTION=true as well. See docs/modules/07-testing-modules-locally.md.
    $testKeysEnabled = \Crater\Support\Modules\TestKeys::enabled(
        filter_var(env('MARKETPLACE_TEST_MODE', false), FILTER_VALIDATE_BOOLEAN),
        env('APP_ENV') === 'production',
        filter_var(env('MARKETPLACE_ALLOW_TEST_KEYS_IN_PRODUCTION', false), FILTER_VALIDATE_BOOLEAN)
    );

    return \Crater\Support\Modules\TestKeys::filter(array_merge($shipped, $keys), $testKeysEnabled);
};

return [

    // Base URL of the marketplace API host (config only — never taken from user input).
    'url' => rtrim((string) env('MARKETPLACE_URL'), '/'),

    // Path prefix of the versioned API.
    'api_prefix' => env('MARKETPLACE_API_PREFIX', '/api/v1'),

    // Only for local development against http://localhost marketplaces.
    'allow_insecure' => (bool) env('MARKETPLACE_ALLOW_INSECURE', false),

    // Expected JWT claims.
    'issuer' => env('MARKETPLACE_ISSUER'),
    'audience' => env('MARKETPLACE_AUDIENCE', 'tucbook-installation'),

    // Signing public keys by `kid`. The verifier pins the algorithm per kid.
    'keys' => $parseKeys(),

    // True only when throwaway TEST licences may be verified (never the case in production by default).
    'test_keys_enabled' => \Crater\Support\Modules\TestKeys::enabled(
        filter_var(env('MARKETPLACE_TEST_MODE', false), FILTER_VALIDATE_BOOLEAN),
        env('APP_ENV') === 'production',
        filter_var(env('MARKETPLACE_ALLOW_TEST_KEYS_IN_PRODUCTION', false), FILTER_VALIDATE_BOOLEAN)
    ),

    // Optional JWKS (e.g. https://tucnow.in/.well-known/jwks.json). Adds signing keys by `kid` on top of the
    // static ones above (which always win). Empty = off (default; keys shipped with the release only).
    'jwks_url' => (string) env('MARKETPLACE_JWKS_URL', ''),
    'jwks_ttl' => (int) env('MARKETPLACE_JWKS_TTL', 600),

    // HTTP behaviour.
    'http' => [
        'connect_timeout' => (float) env('MARKETPLACE_CONNECT_TIMEOUT', 3),
        'timeout' => (float) env('MARKETPLACE_TIMEOUT', 8),
        'retries' => (int) env('MARKETPLACE_RETRIES', 2),
        'retry_sleep_ms' => (int) env('MARKETPLACE_RETRY_SLEEP_MS', 200),
    ],

    // Licence timing.
    'clock_skew' => (int) env('MARKETPLACE_CLOCK_SKEW', 300), // seconds
    'default_refresh_after' => (int) env('MARKETPLACE_REFRESH_AFTER', 21600), // seconds (6 h)
    'default_grace_days' => (int) env('MARKETPLACE_GRACE_DAYS', 14),
    'refresh_jitter' => 0.2, // ±20 % so installations don't refresh in lock-step

    // Company ids that keep access to every module forever (existing production tenants:
    // Portmytech = 1, TUC Now Solutions = 2). They never depend on the marketplace being reachable.
    'grandfathered_company_ids' => array_values(array_filter(array_map(
        'intval',
        explode(',', (string) env('MARKETPLACE_GRANDFATHERED_COMPANY_IDS', '1,2'))
    ))),

    // `php artisan modules:grant-local` writes DB rows with source=manual. They are only honoured
    // when this flag is on (default off in production) so a DB edit cannot unlock modules.
    'allow_local_grants' => (bool) env('MODULES_ALLOW_LOCAL_GRANTS', env('APP_ENV') !== 'production'),

    // Stock Crater downloaded + unzipped marketplace ZIPs and ran them (remote code execution,
    // impossible on Vercel's read-only filesystem). Disabled; even if switched on it only works when
    // APP_ENV=local.
    'allow_remote_install' => (bool) env('MODULES_ALLOW_REMOTE_INSTALL', false),

    // Append manifest `menu` entries of enabled modules to the sidebar menu. Keep off until the
    // frontend routes for those pages exist (MOD-5).
    'inject_menu' => (bool) env('MODULES_INJECT_MENU', false),

    // Platform version advertised to the marketplace and checked against `requires_platform`.
    'platform_version' => env('PLATFORM_VERSION', '1.0.0'),

    // Hub-managed third-party credentials (docs/enterprise-platform/20-hub-credentials.md). OFF by default:
    // resolution order when on is hub service token -> per-company row -> env. Proxy URLs must be https.
    'credentials' => [
        'enabled' => (bool) env('MARKETPLACE_CREDENTIALS_ENABLED', false),
        'proxy' => [
            'ai' => env('MARKETPLACE_PROXY_AI_URL'),       // OpenAI-compatible base (.../chat/completions)
            'gsp' => env('MARKETPLACE_PROXY_GSP_URL'),     // POST {url}/{operation}
            'plaid' => env('MARKETPLACE_PROXY_PLAID_URL'), // Plaid-shaped paths (/transactions/sync ...)
        ],
        'token_ttl' => (int) env('MARKETPLACE_CREDENTIALS_TOKEN_TTL', 120),
        'negative_ttl' => (int) env('MARKETPLACE_CREDENTIALS_NEGATIVE_TTL', 60),
    ],

    // Shared secret that guards GET /internal/modules/refresh (Vercel Cron). Empty = route disabled.
    'cron_secret' => env('CRON_SECRET'),
];
