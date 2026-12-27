<?php

/*
| Backend contracts for the store apps (docs/mobile/08-backend-delivered.md). Everything is env-driven so a policy change never needs
| an app release or a code change: edit the env var on Vercel and redeploy (env changes apply only to deployments built afterwards).
*/
return [
    // GET /api/v1/app/version-policy. force_update is true when the flag is set OR the caller's version is below `minimum`.
    'version_policy' => [
        'android' => [
            'minimum' => env('APP_MIN_VERSION_ANDROID', '0.0.0'),
            'latest' => env('APP_LATEST_VERSION_ANDROID', ''),
            'store_url' => env('APP_STORE_URL_ANDROID', 'https://play.google.com/store/apps/details?id=com.tucbook.app'),
            'force_update' => (bool) env('APP_FORCE_UPDATE_ANDROID', false),
        ],
        'ios' => [
            'minimum' => env('APP_MIN_VERSION_IOS', '0.0.0'),
            'latest' => env('APP_LATEST_VERSION_IOS', ''),
            'store_url' => env('APP_STORE_URL_IOS', ''),
            'force_update' => (bool) env('APP_FORCE_UPDATE_IOS', false),
        ],
    ],

    // In-app account deletion (Apple 5.1.1(v) / Google Play). The account stays usable and cancellable during the grace period.
    'account_deletion' => [
        'grace_days' => (int) env('ACCOUNT_DELETION_GRACE_DAYS', 14), // 0 = erase immediately
    ],

    // Push notifications through Expo. Disabled unless PUSH_ENABLED=true; tokens are still stored while disabled.
    'push' => [
        'enabled' => (bool) env('PUSH_ENABLED', false),
        'endpoint' => env('EXPO_PUSH_ENDPOINT', 'https://exp.host/--/api/v2/push/send'),
        'receipts_endpoint' => env('EXPO_PUSH_RECEIPTS_ENDPOINT', 'https://exp.host/--/api/v2/push/getReceipts'),
        'access_token' => env('EXPO_ACCESS_TOKEN'), // optional (enhanced push security); never logged
        'batch_size' => 100,                        // Expo accepts at most 100 messages per request
        'timeout' => 5,                             // seconds; a slow push service must never stall a request
        'max_devices_per_user' => 20,
    ],

    // Presigned uploads for files above the 64 KB edge body limit.
    'uploads' => [
        'disk' => env('UPLOADS_DISK'),              // null = r2 when configured, else the media disk
        'max_bytes' => (int) env('UPLOADS_MAX_BYTES', 10 * 1024 * 1024),
        'expiry_seconds' => (int) env('UPLOADS_PRESIGN_SECONDS', 300),
        'confirm_grace_seconds' => 600,             // confirm may arrive this long after the URL expired
        'allowed_types' => ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'application/pdf' => 'pdf'],
        // PUT-to-app fallback used when the disk is not S3/R2 (tests, local development). Never on in production by default.
        'allow_local_driver' => env('UPLOADS_ALLOW_LOCAL', null),
    ],
];
