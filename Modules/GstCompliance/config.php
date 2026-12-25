<?php

/*
 * GST compliance module configuration. Everything that depends on GSTN/NIC rules or vendor behaviour is CONFIG so it can be
 * corrected after sandbox certification without code changes. Items marked UNVERIFIED have not been checked against a live
 * sandbox (see docs/enterprise-platform/16-gst-compliance.md).
 */
return [
    // fake | cleartax | mastersindia. `fake` is refused outside local/testing unless GST_ALLOW_FAKE_GSP=true.
    'default_provider' => env('GST_GSP_PROVIDER', 'cleartax'),
    'allow_fake' => (bool) env('GST_ALLOW_FAKE_GSP', false),

    // Adapters ship DISABLED: they are skeletons until a vendor sandbox contract exists and the adapter is certified.
    'providers' => [
        'cleartax' => ['enabled' => (bool) env('GST_CLEARTAX_ENABLED', false), 'base_url' => env('GST_CLEARTAX_URL'), 'sandbox_url' => env('GST_CLEARTAX_SANDBOX_URL')],
        'mastersindia' => ['enabled' => (bool) env('GST_MASTERSINDIA_ENABLED', false), 'base_url' => env('GST_MASTERSINDIA_URL'), 'sandbox_url' => env('GST_MASTERSINDIA_SANDBOX_URL')],
    ],

    // Token is refreshed when it has fewer than this many seconds left.
    'token_skew_seconds' => 120,
    // Inline retries of one GSP call for transient/rate-limit errors (the outbox retries across requests on top of this).
    'inline_retries' => 2,
    'inline_backoff_ms' => [300, 1200],

    // Outbox backoff (seconds) per attempt number; attempts beyond max_attempts -> dead (visible in the UI, manual retry).
    'outbox_backoff' => [60, 300, 900, 3600, 21600, 43200, 86400],
    'outbox_max_attempts' => 8,
    'outbox_batch' => 20,
    'outbox_lock_seconds' => 120,

    // Vendor/NIC error code -> GspException kind. UNVERIFIED: extend from the vendor sandbox error catalogue.
    'error_codes' => [
        '2150' => 'duplicate',   // NIC: duplicate IRN
        '1005' => 'auth',        // NIC: invalid token
        '2283' => 'validation',
    ],

    'einvoice' => [
        // IRP cancellation window (hours after ack date). UNVERIFIED against current GSTN notifications.
        'cancel_window_hours' => 24,
        'reasons' => ['1' => 'Duplicate', '2' => 'Data entry mistake', '3' => 'Order cancelled', '4' => 'Others'],
        'doc_number_max' => 16,
    ],

    'ewb' => [
        // Consignment value (minor units) above which an e-way bill is required for supply of goods. UNVERIFIED / state rules differ.
        'threshold' => 5000000,
        'max_distance_km' => 4000,
        'km_per_day' => 100,
        'expiring_hours' => 8,
        'cancel_window_hours' => 24,
        'cancel_reasons' => ['1' => 'Duplicate', '2' => 'Order cancelled', '3' => 'Data entry mistake', '4' => 'Others'],
        'vehicle_reasons' => ['1' => 'Breakdown', '2' => 'Transshipment', '3' => 'Others', '4' => 'First time'],
        'modes' => ['1' => 'Road', '2' => 'Rail', '3' => 'Air', '4' => 'Ship'],
    ],

    'gstr2b' => [
        // Amount tolerance per document (minor units) for the "tolerance" match level.
        'tolerance_minor' => 100,
        'fuzzy_days' => 5,
        'fuzzy_distance' => 2,
        'books_lookback_months' => 12,
    ],

    'tds' => [
        // Challan due day of the following month (March deductions: 30 April). UNVERIFIED: confirm with the CA.
        'due_day' => 7,
        // Quarter due dates for 26Q filing (month-day): Q1 31 Jul, Q2 31 Oct, Q3 31 Jan, Q4 31 May.
        'filing_due' => ['1' => '07-31', '2' => '10-31', '3' => '01-31', '4' => '05-31'],
    ],
];
