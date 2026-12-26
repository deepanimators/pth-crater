<?php

/*
| Service API (Hub <-> TUC Book billing integration, contract v1). Everything here is OFF by default:
| with SERVICE_API_KEYS_ENABLED=false every /api/v1/service/* route answers 404. See docs/integrations/hub-billing.md.
*/
return [
    'enabled' => (bool) env('SERVICE_API_KEYS_ENABLED', false),

    // requests per minute per key (HTTP 429 + Retry-After above this)
    'rate_limit' => (int) env('SERVICE_API_RATE_LIMIT', 120),

    // failed key attempts per minute per (key prefix + client IP) before 429, and a per-IP ceiling over all prefixes.
    // Only invalid credentials are counted/blocked: a valid key is never locked out by failures from its own IP.
    'auth_fail_limit' => (int) env('SERVICE_API_AUTH_FAIL_LIMIT', 30),
    'auth_fail_ip_limit' => (int) env('SERVICE_API_AUTH_FAIL_IP_LIMIT', 300),

    // `php artisan book:api-audit:prune` deletes service_api_audit rows older than this many days
    'audit_retention_days' => (int) env('SERVICE_API_AUDIT_RETENTION_DAYS', 90),

    'scopes' => [
        'customers:write', 'invoices:write', 'invoices:read', 'payments:write',
        'credit-notes:write', 'documents:read', 'tax:read',
    ],

    'pdf_link' => [
        'default_ttl' => 900,
        'max_ttl' => 86400,
        // HMAC secret of the public PDF links. Rotate it to revoke every outstanding link at once.
        // SERVICE_API_SIGNING_SECRET_PREVIOUS keeps links signed with the old secret valid during an overlap.
        'secret' => env('SERVICE_API_SIGNING_SECRET'),
        'previous_secret' => env('SERVICE_API_SIGNING_SECRET_PREVIOUS'),
    ],

    // a claimed external_ref without a document older than this is considered abandoned (crash) and re-checked
    'claim_stale_seconds' => 120,
];
