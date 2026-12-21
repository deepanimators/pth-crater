<?php

namespace Crater\Services\Gst;

use Crater\Models\CompanySetting;
use Crater\Support\Gst\Gstin;
use Illuminate\Support\Facades\DB;

/**
 * Who is the supplier: the GSTIN being reported and its state. The company may hold several GSTINs
 * (setting `gst_numbers`, one per line, optional " - label"); the invoice "GST No" custom field says which one an
 * invoice was issued under. `companies.gstin` / `companies.state_code` are the fallback when the setting is empty.
 */
class GstContext
{
    /** @var int */
    public $companyId;

    /** @var string|null */
    public $gstin;

    /** @var string|null */
    public $stateCode;

    /** @var string[] all GSTINs of the company */
    public $allGstins = [];

    /** @var bool restrict documents to invoices issued under $gstin */
    public $filterByGstin = false;

    public static function for(int $companyId, ?string $gstin = null): self
    {
        $ctx = new self();
        $ctx->companyId = $companyId;

        $raw = (string) CompanySetting::getSetting('gst_numbers', $companyId);
        $list = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            $n = Gstin::normalize(explode(' - ', $line)[0]);
            if ($n) {
                $list[] = $n;
            }
        }

        $company = DB::table('companies')->where('id', $companyId)->first();
        $ownGstin = $company && property_exists($company, 'gstin') ? Gstin::normalize($company->gstin) : null;
        $ownState = $company && property_exists($company, 'state_code') ? Gstin::canonicalState($company->state_code) : null;

        if ($ownGstin) {
            $list[] = $ownGstin;
        }
        $ctx->allGstins = array_values(array_unique($list));

        $gstin = Gstin::normalize($gstin);
        if ($gstin) {
            $ctx->gstin = $gstin;
            $ctx->filterByGstin = count($ctx->allGstins) > 1;
        } else {
            $ctx->gstin = $ownGstin ?: ($ctx->allGstins[0] ?? null);
            $ctx->filterByGstin = false;
        }

        $ctx->stateCode = Gstin::stateCode($ctx->gstin) ?: $ownState;

        return $ctx;
    }
}
