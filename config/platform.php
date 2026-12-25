<?php

/*
| Platform (installation-wide) administrators. These are NOT tenant owners: they may touch things that
| affect every company (file disks, whole-database backups, global settings, mail server env, marketplace
| token). Comma-separated list of user e-mails in PLATFORM_ADMIN_EMAILS. Empty = nobody (default deny).
*/
return [
    'admin_emails' => array_values(array_filter(array_map(
        fn ($e) => strtolower(trim($e)),
        explode(',', (string) env('PLATFORM_ADMIN_EMAILS', ''))
    ))),
];
