<?php

/*
| Security hardening switches (docs/ai-enterprise/03 section A). All env driven; defaults are safe for
| production rollout (nothing locks existing users out until you flip the flags).
*/
return [
    'mfa' => [
        // Challenge users that enrolled TOTP (session users get 403 mfa_required until they verify).
        'enabled' => env('SECURITY_MFA_ENABLED', false),
        // Owner/admin accounts without MFA get 403 mfa_enrolment_required once enforcement is on...
        'enforce_for_admins' => env('SECURITY_MFA_ENFORCE_ADMINS', false),
        // ...but only after this date (Y-m-d) so admins have a grace period. Empty = immediately.
        'grace_until' => env('SECURITY_MFA_GRACE_UNTIL'),
        'issuer' => env('SECURITY_MFA_ISSUER', 'TUC Book'),
        // Per-company switch: company setting `enforce_mfa_for_admins` = YES enforces for that company's
        // owner/admins even when the global flag above is off (see EnforceMfa).
    ],

    'password' => [
        'min_length' => 12,
        // Online HIBP k-anonymity check. Fails OPEN (offline safe) when the API is unreachable.
        'check_compromised' => env('SECURITY_PASSWORD_CHECK_COMPROMISED', false),
    ],

    'login_lockout' => [
        'free_attempts' => 5,       // failures allowed before lockout starts
        'base_minutes' => 1,        // first lockout; doubles per further failure batch
        'max_minutes' => 60,
        'window_minutes' => 60,     // failure counter memory
    ],

    // [max attempts, decay minutes]; matched against the request path (Str::is), first class wins.
    'throttles' => [
        'login' => [
            'limit' => [5, 1],
            'paths' => ['login', 'api/v1/auth/login', 'api/v1/auth/reset/password', 'api/v1/mfa/challenge', '*/customer/login'],
        ],
        'heavy' => [
            'limit' => [20, 1],
            'paths' => ['*/pdf', '*/pdf/*', 'reports/*', 'api/v1/accounting/reports/*', 'api/v1/reports/*', 'api/v1/*/reports/*'],
        ],
        'import' => [
            'limit' => [10, 1],
            'paths' => ['api/v1/*/import', 'api/v1/*/import/*', 'api/v1/*/imports', 'api/v1/*/imports/*', 'api/v1/import', 'api/v1/import/*'],
        ],
    ],

    // Cache store used for rate-limit counters and login lockout. null = the default store, but never `array`
    // (it resets every request) outside local/testing: then the `database` store (table `cache`) is used.
    'throttle_store' => env('SECURITY_THROTTLE_STORE'),

    'headers' => [
        'csp_enforce' => env('SECURITY_CSP_ENFORCE', false), // false = Report-Only (recommended first)
        'hsts_max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000), // seconds; 0 disables HSTS
        'hsts_subdomains' => env('SECURITY_HSTS_SUBDOMAINS', false), // enable only when every subdomain serves HTTPS
    ],
];
