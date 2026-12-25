<?php

/*
| DPDP module (Modules/Privacy). The statutory clocks below are CONFIGURATION, not legal advice: confirm them with counsel
| (docs/enterprise-platform/14-platform-security-features.md section 3). A company may override the request SLA with the company
| setting `privacy_request_sla_days`.
*/
return [
    // Data-principal request (access, correction, erasure, nominee) service level, in days from receipt.
    'request_sla_days' => (int) env('PRIVACY_REQUEST_SLA_DAYS', 30),

    // Once, if justified, the due date can be moved by at most this many days.
    'request_max_extension_days' => (int) env('PRIVACY_REQUEST_MAX_EXTENSION_DAYS', 30),

    // "Due soon" warning window.
    'due_soon_days' => 5,

    // Breach: notify the Data Protection Board (and affected principals) within this many hours of becoming aware.
    'breach_notify_hours' => (int) env('PRIVACY_BREACH_NOTIFY_HOURS', 72),

    // Rows per section of a data-principal export (the answer must stay below the 4.5 MB hosting limit).
    'export_max_rows' => 1000,
];
