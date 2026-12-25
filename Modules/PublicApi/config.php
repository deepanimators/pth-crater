<?php

return [
    // Outbound webhook payload cap (bytes). Larger payloads are replaced by {id, truncated: true}.
    'max_payload_bytes' => (int) env('PUBLIC_API_WEBHOOK_MAX_BYTES', 65536),

    // An endpoint is switched off after this many consecutive failed attempts.
    'disable_after_failures' => (int) env('PUBLIC_API_WEBHOOK_DISABLE_AFTER', 25),

    // Seconds to wait after failed attempt n (1-based) before the next one; the last entry repeats.
    'retry_schedule' => [60, 300, 1800, 7200, 21600, 43200, 86400],

    // Attempts (first try included) before a delivery is marked dead. Dead deliveries can be replayed.
    'max_attempts' => (int) env('PUBLIC_API_WEBHOOK_MAX_ATTEMPTS', 8),

    'delivery_timeout' => 10,
    'retention_days' => 30,
    'max_endpoints_per_company' => 10,
    'max_keys_per_company' => 25,
];
