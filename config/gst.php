<?php

/*
 * India GST reference data. All values here are CONFIGURATION, not logic: update them when the law changes.
 * Every figure is flagged for CA review in docs/ai-enterprise/06-india-compliance-implementation.md.
 */
return [
    // GST state / UT codes (first two digits of a GSTIN). 96 = foreign country, 97 = other territory, 99 = centre jurisdiction.
    'states' => [
        '01' => 'Jammu and Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh',
        '05' => 'Uttarakhand', '06' => 'Haryana', '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh',
        '10' => 'Bihar', '11' => 'Sikkim', '12' => 'Arunachal Pradesh', '13' => 'Nagaland', '14' => 'Manipur',
        '15' => 'Mizoram', '16' => 'Tripura', '17' => 'Meghalaya', '18' => 'Assam', '19' => 'West Bengal',
        '20' => 'Jharkhand', '21' => 'Odisha', '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh', '24' => 'Gujarat',
        '26' => 'Dadra and Nagar Haveli and Daman and Diu', '27' => 'Maharashtra', '29' => 'Karnataka', '30' => 'Goa',
        '31' => 'Lakshadweep', '32' => 'Kerala', '33' => 'Tamil Nadu', '34' => 'Puducherry',
        '35' => 'Andaman and Nicobar Islands', '36' => 'Telangana', '37' => 'Andhra Pradesh', '38' => 'Ladakh',
        '96' => 'Foreign Country', '97' => 'Other Territory', '99' => 'Centre Jurisdiction',
    ],

    // Legacy codes that may still appear on old GSTINs; mapped to the current code when matching.
    'legacy_state_codes' => ['25' => '26', '28' => '37'],

    // Extra spellings found in free-text address "state" fields (lower case) -> code.
    'state_aliases' => [
        'orissa' => '21', 'pondicherry' => '34', 'jammu & kashmir' => '01', 'j&k' => '01', 'nct of delhi' => '07',
        'new delhi' => '07', 'uttaranchal' => '05', 'tamilnadu' => '33', 'tn' => '33', 'ka' => '29', 'mh' => '27',
        'dl' => '07', 'kl' => '32', 'ts' => '36', 'ap' => '37', 'gj' => '24', 'up' => '09', 'wb' => '19',
        'dadra and nagar haveli' => '26', 'daman and diu' => '26', 'daman & diu' => '26',
        'andaman & nicobar islands' => '35', 'andaman and nicobar' => '35',
    ],

    'treatments' => ['REGISTERED', 'UNREGISTERED', 'COMPOSITION', 'SEZ', 'OVERSEAS', 'CONSUMER'],

    // Rate slabs offered by the tax-type suggestion engine (percent). Edit when the GST Council changes slabs.
    'rate_slabs' => [0, 0.25, 3, 5, 12, 18, 28, 40],

    // GSTR-1 B2CL: inter-state invoice to an unregistered person above this value (minor units: 100000 rupees).
    'b2cl_threshold' => 10000000,
    // invoices dated before this day (the limit was Rs 2.5 lakh) use b2cl_threshold_before (minor units)
    'b2cl_threshold_changed_on' => '2024-08-01',
    'b2cl_threshold_before' => 25000000,

    // Minimum HSN digits on the HSN summary (4 up to INR 5 crore turnover, 6 above) - shown as a warning only.
    'hsn_min_digits' => 4,

    // Unit name (lower case) -> GST UQC code for the HSN summary. Anything else is reported as OTH.
    'uqc' => [
        'pcs' => 'PCS', 'piece' => 'PCS', 'pieces' => 'PCS', 'nos' => 'NOS', 'no' => 'NOS', 'unit' => 'UNT', 'units' => 'UNT',
        'kg' => 'KGS', 'kgs' => 'KGS', 'kilogram' => 'KGS', 'g' => 'GMS', 'gm' => 'GMS', 'gms' => 'GMS',
        'l' => 'LTR', 'ltr' => 'LTR', 'litre' => 'LTR', 'liter' => 'LTR', 'ml' => 'MLT', 'm' => 'MTR', 'mtr' => 'MTR',
        'meter' => 'MTR', 'metre' => 'MTR', 'box' => 'BOX', 'set' => 'SET', 'pair' => 'PRS', 'dozen' => 'DOZ',
        'hour' => 'OTH', 'hours' => 'OTH', 'day' => 'OTH', 'month' => 'OTH', 'service' => 'OTH',
    ],

    // Bill of Supply lines (no tax) are reported in the nil/exempt table. 'exempt' -> expt_amt, 'nil' -> nil_amt.
    'bill_of_supply_as' => 'exempt',

    // Names (upper case, substring) that identify the GST components in taxes.name. Same convention as the ledger
    // (PostingService::taxAccountCode), so GSTR totals tie to accounts 2200/2210/2220.
    'component_markers' => [
        'CGST' => 'camt', 'SGST' => 'samt', 'UTGST' => 'samt', 'IGST' => 'iamt', 'CESS' => 'csamt',
    ],
];
