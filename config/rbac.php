<?php

/*
| Granular RBAC: abilities per module and action, named `<action>-<module>` (Bouncer, scoped per company), plus role templates.
| Company owners always pass every check (unchanged). Every ability listed here must also exist in config/abilities.php (that list
| feeds the role editor); tests/Unit/Generated/RbacTest.php enforces it.
*/
return [
    'actions' => ['view', 'create', 'edit', 'delete', 'approve', 'export'],

    // module => actions that exist for it (ability = "<action>-<module>")
    'modules' => [
        'accounting' => ['view', 'create', 'edit', 'delete', 'approve', 'export'],
        'purchases' => ['view', 'create', 'edit', 'delete', 'approve', 'export'],
        'banking' => ['view', 'create', 'edit', 'delete', 'approve', 'export'],
        'audit-log' => ['view', 'export'],
        'privacy' => ['view', 'create', 'edit', 'approve', 'export'],
    ],

    // Last path segment of a write request that means "approve" (post, reverse, void, reconcile, receive, convert).
    'approve_segments' => ['void', 'reverse', 'receive', 'convert', 'categorize', 'auto-categorize', 'match'],

    // Before the granular abilities existed the read-only Auditor role carried view-accounting / view-audit-log only. While true,
    // those still open the new gates below; set RBAC_LEGACY_FALLBACK=false once every Auditor role has been refreshed
    // (php artisan roles:seed-templates --refresh).
    'legacy_fallback' => (bool) env('RBAC_LEGACY_FALLBACK', true),
    'legacy_map' => [
        'banking.view' => ['view-accounting'],
        'audit-log.export' => ['view-audit-log'],
    ],

    /*
    | Role templates, created per company by `php artisan roles:seed-templates` and for new companies in Company::setupRoles().
    | `modules`: module => actions (all module abilities); `legacy`: extra ability keys from config/abilities.php,
    | either exact keys or a prefix ending in `*` (e.g. 'view-*' = every view-... ability, 'dashboard' exact).
    | Existing roles with the same name are never touched unless --refresh is given.
    */
    'templates' => [
        'owner' => [
            'title' => 'Owner',
            'modules' => '*',
            'legacy' => ['*'],
        ],
        'admin' => [
            'title' => 'Admin',
            'modules' => [
                'accounting' => ['view', 'create', 'edit', 'delete', 'approve', 'export'],
                'purchases' => ['view', 'create', 'edit', 'delete', 'approve', 'export'],
                'banking' => ['view', 'create', 'edit', 'delete', 'approve', 'export'],
                'audit-log' => ['view'],
                'privacy' => ['view', 'create', 'edit'],
            ],
            'legacy' => ['*'],
        ],
        'accountant' => [
            'title' => 'Accountant',
            'modules' => [
                'accounting' => ['view', 'create', 'edit', 'approve', 'export'],
                'purchases' => ['view', 'create', 'edit', 'approve', 'export'],
                'banking' => ['view', 'create', 'edit', 'approve', 'export'],
            ],
            'legacy' => ['view-*', 'dashboard', 'create-expense', 'edit-expense', 'create-payment', 'edit-payment', 'create-invoice', 'edit-invoice'],
        ],
        'viewer' => [
            'title' => 'Viewer',
            'modules' => [
                'accounting' => ['view'],
                'purchases' => ['view'],
                'banking' => ['view'],
            ],
            'legacy' => ['view-*', 'dashboard'],
        ],
        'auditor' => [
            'title' => 'Auditor',
            'modules' => [
                'accounting' => ['view', 'export'],
                'purchases' => ['view', 'export'],
                'banking' => ['view', 'export'],
                'audit-log' => ['view', 'export'],
                'privacy' => ['view', 'export'],
            ],
            'legacy' => ['view-*', 'dashboard'],
        ],
        'sales' => [
            'title' => 'Sales',
            'modules' => [],
            'legacy' => [
                'view-customer', 'create-customer', 'edit-customer', 'view-item', 'view-tax-type', 'view-custom-field',
                'view-invoice', 'create-invoice', 'edit-invoice', 'send-invoice',
                'view-estimate', 'create-estimate', 'edit-estimate', 'send-estimate',
                'view-payment', 'create-payment', 'dashboard',
            ],
        ],
    ],
];
