<?php

/*
 * Allow-list for POST /api/v1/company/settings (UpdateCompanySettingsController).
 * A tenant owner may only write keys that are listed here (exact) or that start with one of the prefixes.
 * Reserved names (marketplace_*, licence/token/secret material) can never be written through this endpoint.
 * Add a key here when a new company-level preference ships.
 */
return [
    'keys' => [
        'currency', 'time_zone', 'language', 'fiscal_year', 'carbon_date_format', 'moment_date_format',
        'notification_email', 'tax_per_item', 'discount_per_item', 'retrospective_edits', 'save_pdf_to_disk',
        'bulk_exchange_rate_configured', 'automatically_expire_public_links', 'link_expiry_days',
        'admin_page_title', 'profile_complete', 'gst_numbers', 'payment_details', 'enforce_mfa_for_admins',
    ],

    'prefixes' => [
        'invoice_', 'estimate_', 'payment_', 'bill_', 'bill_of_supply_', 'notify_', 'customer_portal_',
        'accounting_', 'gst_',
    ],

    'reserved_prefixes' => ['marketplace_', 'module_', 'license', 'api_', 'secret', 'token'],
];
