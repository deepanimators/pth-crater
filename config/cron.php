<?php

return [
    // Shared secret for GET|POST /internal/cron/run (Vercel Cron sends `Authorization: Bearer $CRON_SECRET`).
    // Empty = the route answers 404. Same secret as the licence refresh trigger.
    'secret' => env('CRON_SECRET'),

    // Wall-clock budget of one run; tasks and items stop when it is used up (rest happens next trigger).
    'max_seconds' => (int) env('CRON_MAX_SECONDS', 40),

    // How long a second trigger waits for a running one before answering "busy" (seconds).
    'lock_wait' => (float) env('CRON_LOCK_WAIT', 3),
];
