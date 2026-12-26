<?php

namespace Crater\Support\Gst;

use Crater\Models\CompanySetting;

/**
 * Minimum HSN digits by aggregate turnover (Notification 78/2020-CT): 4 digits up to INR 5 crore, 6 digits above.
 * Used as a non-blocking WARNING by the GSTR-1 export issues list and on item save; never rejects data.
 * The company's aggregate turnover is the setting `gst_aggregate_turnover` (minor units); unknown -> the lower bound.
 */
class HsnDigits
{
    public static function required(int $companyId): int
    {
        $turnover = null;
        try {
            $turnover = CompanySetting::getSetting('gst_aggregate_turnover', $companyId);
        } catch (\Throwable $e) {
            // settings unavailable: lower bound
        }

        if (is_numeric($turnover) && (int) $turnover > (int) config('gst.hsn_turnover_limit', 5000000000)) {
            return (int) config('gst.hsn_min_digits_above', 6);
        }

        return (int) config('gst.hsn_min_digits', 4);
    }

    /** @return array{code:string,message_key:string,params:array{digits:int,have:int}}|null null when the code is fine or empty */
    public static function warning($hsn, int $companyId): ?array
    {
        $hsn = preg_replace('/\s+/', '', (string) $hsn);
        if ($hsn === '') {
            return null; // a missing HSN is the separate `missing_hsn_sac` warning
        }

        $need = self::required($companyId);
        if (strlen($hsn) >= $need) {
            return null;
        }

        return ['code' => 'hsn_below_min_digits', 'message_key' => 'gst.hsn_min_digits', 'params' => ['digits' => $need, 'have' => strlen($hsn)]];
    }
}
