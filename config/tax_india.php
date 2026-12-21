<?php

/*
 * TDS / TCS master data (B6). RATES AND THRESHOLDS LIVE HERE, NOT IN CODE: `php artisan tax:seed-sections` copies them
 * into each company's tds_sections / tcs_sections tables (versioned by effective_from) where the owner can edit them.
 * rate_*  = percent as written in the Income-tax Act (stored as basis points, 2 => 200 bp)
 * threshold_* = INR (stored as minor units)
 *
 * EVERY FIGURE BELOW IS UNVERIFIED AGAINST THE CURRENT FINANCE ACT - a CA must confirm before production use
 * (see docs/ai-enterprise/06-india-compliance-implementation.md).
 */
return [
    'effective_from' => '2025-04-01',

    // Higher rate when the deductee has no PAN (s.206AA / 206CC): percent, applied as max(rate, this).
    'no_pan_rate' => 20,

    'tds' => [
        '194C-IND' => ['description' => 'Contractors - individual / HUF', 'rate_individual' => 1, 'rate_other' => 1, 'threshold_single' => 30000, 'threshold_annual' => 100000],
        '194C' => ['description' => 'Contractors - others', 'rate_individual' => 2, 'rate_other' => 2, 'threshold_single' => 30000, 'threshold_annual' => 100000],
        '194J-A' => ['description' => 'Fees for technical services / call centre', 'rate_individual' => 2, 'rate_other' => 2, 'threshold_single' => 0, 'threshold_annual' => 50000],
        '194J-B' => ['description' => 'Professional fees / royalty', 'rate_individual' => 10, 'rate_other' => 10, 'threshold_single' => 0, 'threshold_annual' => 50000],
        '194H' => ['description' => 'Commission / brokerage', 'rate_individual' => 2, 'rate_other' => 2, 'threshold_single' => 0, 'threshold_annual' => 20000],
        '194I-A' => ['description' => 'Rent - plant and machinery', 'rate_individual' => 2, 'rate_other' => 2, 'threshold_single' => 0, 'threshold_annual' => 600000],
        '194I-B' => ['description' => 'Rent - land, building, furniture', 'rate_individual' => 10, 'rate_other' => 10, 'threshold_single' => 0, 'threshold_annual' => 600000],
        '194A' => ['description' => 'Interest other than interest on securities', 'rate_individual' => 10, 'rate_other' => 10, 'threshold_single' => 0, 'threshold_annual' => 50000],
        '194Q' => ['description' => 'Purchase of goods above INR 50 lakh', 'rate_individual' => 0.1, 'rate_other' => 0.1, 'threshold_single' => 0, 'threshold_annual' => 5000000],
    ],

    'tcs' => [
        '206C-SCRAP' => ['description' => 'Sale of scrap', 'rate_individual' => 1, 'rate_other' => 1, 'threshold_single' => 0, 'threshold_annual' => 0],
        '206C-ALCOHOL' => ['description' => 'Alcoholic liquor for human consumption', 'rate_individual' => 1, 'rate_other' => 1, 'threshold_single' => 0, 'threshold_annual' => 0],
        '206C-MINERALS' => ['description' => 'Minerals - coal, lignite, iron ore', 'rate_individual' => 1, 'rate_other' => 1, 'threshold_single' => 0, 'threshold_annual' => 0],
        '206C-VEHICLE' => ['description' => 'Motor vehicle above INR 10 lakh', 'rate_individual' => 1, 'rate_other' => 1, 'threshold_single' => 1000000, 'threshold_annual' => 0],
        '206C-1G' => ['description' => 'Overseas remittance / tour package (LRS)', 'rate_individual' => 20, 'rate_other' => 20, 'threshold_single' => 0, 'threshold_annual' => 1000000],
        'GST-52' => ['description' => 'GST TCS by e-commerce operator (s.52 CGST)', 'rate_individual' => 0.5, 'rate_other' => 0.5, 'threshold_single' => 0, 'threshold_annual' => 0],
    ],
];
