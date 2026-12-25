<?php

namespace Modules\GstCompliance\Gsp;

/**
 * The only surface the module talks to a GST Suvidha Provider (GSP/ASP) through. One adapter per vendor; the module never
 * speaks to NIC (IRP / e-way bill portal) or the GST portal directly and never becomes a GSP itself.
 *
 * Results are NORMALISED arrays so the module is vendor-neutral (adapters translate; dates are 'Y-m-d H:i:s' in IST):
 *   generateIrn    -> irn, ack_no, ack_date, signed_invoice, signed_qr
 *   getIrn         -> same as generateIrn (+ status ACT|CNL)
 *   cancelIrn      -> irn, cancel_date
 *   generateEwb    -> ewb_no, ewb_date, valid_upto
 *   updateEwbVehicle / extendEwb -> ewb_no, valid_upto, updated_at
 *   cancelEwb      -> ewb_no, cancel_date
 *   getEwb         -> ewb_no, ewb_date, valid_upto, status (ACT|CNL), vehicle_no
 *   getGstr2b      -> the GSTR-2B JSON document as the portal serves it (decoded array)
 *   setImsActions  -> accepted (int), rejected (int), pending (int)
 *
 * Errors are thrown as GspException (kind: auth | validation | duplicate | not_found | rate_limit | transient | permanent).
 * `$idempotencyKey` is stable for one logical request: a retry with the same key must never create a second IRN / EWB.
 */
interface GspClient
{
    public function authenticate(GspCredentials $credentials): GspToken;

    public function generateIrn(GspSession $session, array $payload, string $idempotencyKey): array;

    public function getIrn(GspSession $session, string $irn): array;

    public function cancelIrn(GspSession $session, string $irn, string $reasonCode, string $remark): array;

    public function generateEwb(GspSession $session, array $payload, string $idempotencyKey): array;

    public function updateEwbVehicle(GspSession $session, string $ewbNo, array $partB): array;

    public function extendEwb(GspSession $session, string $ewbNo, array $extension): array;

    public function cancelEwb(GspSession $session, string $ewbNo, string $reasonCode, string $remark): array;

    public function getEwb(GspSession $session, string $ewbNo): array;

    public function getGstr2b(GspSession $session, string $period): array;

    public function setImsActions(GspSession $session, array $actions): array;
}
