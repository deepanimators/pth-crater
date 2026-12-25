<?php

/*
| Tenant isolation, second wall (docs/enterprise-platform/09 + 14).
|
|  - scope.enabled : Eloquent global scope (BelongsToTenant trait) adds `company_id = <current company>` to every query of the
|                    models that opted in. OFF by default; the request context is set by the `tenant` middleware.
|  - rls.enforce   : Postgres row level security. OFF by default. When true the Postgres connection sets
|                    `app.company_id` with set_config(..., true) (= SET LOCAL) inside a transaction, so it is safe under
|                    pgbouncer transaction pooling. The policies are created by migration 2026_12_27_100000 and switched on per
|                    table with `php artisan rls:apply enable` (never automatically).
*/
return [
    'scope' => [
        'enabled' => (bool) env('TENANT_SCOPE', false),
    ],

    'rls' => [
        'enforce' => (bool) env('RLS_ENFORCE', false),

        // Artisan runs (cron, backfills, migrations) have no tenant; they are trusted and bypass the policies.
        'console_bypass' => (bool) env('RLS_CONSOLE_BYPASS', true),

        // Tables switched on by `rls:apply enable` (phase 1: ledger + banking). audit_logs is phase 1b, see docs/14.
        'tables' => [
            'accounts', 'journal_entries', 'journal_lines', 'bank_accounts', 'bank_transactions',
            'categorization_rules', 'credit_settlements',
        ],

        // Tables that have a company_id column but are read before a tenant is known (login, portal, marketplace).
        // They never get a policy.
        'exclude' => ['users', 'user_company', 'company_settings', 'company_modules', 'licence_events', 'idempotency_keys'],

        // Rows with company_id NULL are global; tenants may insert them (WITH CHECK) but never read them.
        'allow_null_insert' => ['audit_logs'],
    ],
];
