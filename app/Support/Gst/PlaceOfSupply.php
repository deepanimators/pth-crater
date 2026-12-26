<?php

namespace Crater\Support\Gst;

/**
 * Place-of-supply decision (B2). Pure function of: supplier state, recipient (GSTIN/state/treatment) and an optional
 * explicit override. Output tells the tax engine whether CGST+SGST (INTRA) or IGST (INTER / EXPORT) applies.
 *
 * Rules implemented (IGST Act ss.10-13, simplified; see docs for the CA review list):
 *  - OVERSEAS recipient            -> EXPORT, IGST (pos 96)
 *  - explicit place of supply      -> that state
 *  - else recipient state          -> from customer.state_code, GSTIN prefix, billing address state name
 *  - else (unknown recipient state)-> supplier state (rule for unregistered recipients without address)
 *  - SEZ recipient                 -> always INTER (IGST) whatever the state
 *  - intra = POS state == supplier state; otherwise inter.
 */
class PlaceOfSupply
{
    public const INTRA = 'INTRA';
    public const INTER = 'INTER';
    public const EXPORT = 'EXPORT';
    public const UNDETERMINED = 'UNDETERMINED';

    /**
     * @param  string|null  $supplierState   2-digit code of the supplying GSTIN / company
     * @param  array  $recipient  keys: gstin, state_code, state_name, gst_treatment
     * @return array{supply:string,pos:?string,treatment:string,reason:string,tax:array}
     */
    public static function resolve(?string $supplierState, array $recipient = [], ?string $explicitPos = null): array
    {
        $supplierState = Gstin::canonicalState($supplierState);
        $treatment = self::treatment($recipient);

        if ($treatment === 'OVERSEAS') {
            return self::out(self::EXPORT, '96', $treatment, 'overseas_recipient');
        }

        $pos = Gstin::canonicalState($explicitPos ?: null);
        $reason = 'explicit_place_of_supply';

        if (! $pos) {
            $pos = Gstin::canonicalState($recipient['state_code'] ?? null)
                ?: Gstin::stateCode($recipient['gstin'] ?? null)
                ?: Gstin::stateCodeFromName($recipient['state_name'] ?? null);
            $reason = 'recipient_state';
        }

        if (! $pos && $supplierState) {
            $pos = $supplierState;
            $reason = 'recipient_state_unknown_defaulted_to_supplier';
        }

        if (! $supplierState || ! $pos) {
            return self::out(self::UNDETERMINED, $pos, $treatment, 'supplier_state_unknown');
        }

        if ($pos === '96') {
            return self::out(self::EXPORT, '96', $treatment, 'foreign_place_of_supply');
        }

        if ($treatment === 'SEZ') {
            return self::out(self::INTER, $pos, $treatment, 'sez_recipient');
        }

        return self::out($pos === $supplierState ? self::INTRA : self::INTER, $pos, $treatment, $reason);
    }

    /** Effective treatment: stored value, else inferred from the GSTIN. */
    public static function treatment(array $recipient): string
    {
        $stored = strtoupper((string) ($recipient['gst_treatment'] ?? ''));

        if (in_array($stored, (array) config('gst.treatments'), true)) {
            return $stored;
        }

        return Gstin::normalize($recipient['gstin'] ?? null) ? 'REGISTERED' : 'UNREGISTERED';
    }

    /** CGST+SGST (each half the rate) for intra-state, IGST (full rate) for inter-state / export. */
    public static function components(string $supply, float $rate): array
    {
        if ($supply === self::INTRA) {
            return ['CGST' => round($rate / 2, 3), 'SGST' => round($rate / 2, 3)]; // 0.25% -> 0.125 + 0.125 (needs decimal(7,3) columns, G3)
        }

        if ($supply === self::INTER || $supply === self::EXPORT) {
            return ['IGST' => round($rate, 3)];
        }

        return [];
    }

    private static function out(string $supply, ?string $pos, string $treatment, string $reason): array
    {
        return ['supply' => $supply, 'pos' => $pos, 'treatment' => $treatment, 'reason' => $reason];
    }
}
