<?php

namespace Modules\GstCompliance\Ewb;

use Crater\Services\Gst\GstContext;
use Crater\Services\Gst\GstSalesReader;
use Crater\Services\Gst\Gstr1Service;
use Crater\Support\Gst\Gstin;
use Illuminate\Support\Facades\DB;
use Modules\GstCompliance\EInvoice\EInvoiceException;
use Modules\GstCompliance\EInvoice\EInvoicePayloadBuilder;

/**
 * E-way bill Part A (invoice, parties, goods) and Part B (transport) payload from an invoice. Pure read.
 * Field names follow the public EWB generation JSON as understood by the authors (UNVERIFIED against a vendor sandbox).
 *
 * Rules: goods only (service lines are left out; an all-service invoice is rejected), registered B2B recipient or any
 * recipient with a valid state/PIN, Bill of Supply allowed (an e-way bill is about the movement of goods, not tax) but a
 * Bill of Supply total carries no tax. Part B is optional at generation when a transporter ID is given.
 */
class EwayBillPayloadBuilder
{
    private $parties;

    public function __construct(EInvoicePayloadBuilder $parties)
    {
        $this->parties = $parties;
    }

    public static function normaliseVehicle(?string $v): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $v));
    }

    public static function validVehicle(string $v): bool
    {
        return (bool) preg_match('/^[A-Z]{2}[0-9]{1,2}[A-Z]{0,3}[0-9]{4}$/', $v) || (bool) preg_match('/^TR[0-9]{6,7}$/', $v);
    }

    /**
     * @param  array  $transport  trans_mode (1-4), distance_km, vehicle_no?, vehicle_type? (R|O), transporter_id?, transporter_name?, trans_doc_no?, trans_doc_date?
     * @return array{payload:array,gstin:string,warnings:string[],distance_km:int,vehicle_no:?string,transporter_id:?string,trans_mode:?string}
     *
     * @throws EInvoiceException
     */
    public function build(int $companyId, int $invoiceId, array $transport): array
    {
        $inv = DB::table('invoices')->where('company_id', $companyId)->where('id', $invoiceId)->first();
        if (! $inv) {
            throw EInvoiceException::one('invoice', 'invoice_not_found', 'Invoice not found.');
        }
        $errors = [];
        $warnings = [];

        $ctx = GstContext::for($companyId);
        $rows = (new GstSalesReader($ctx))->invoices($inv->invoice_date, $inv->invoice_date);
        $doc = null;
        foreach ($rows as $r) {
            if ($r['id'] === $invoiceId) {
                $doc = $r;
            }
        }
        if (! $doc) {
            throw EInvoiceException::one('invoice', 'invoice_not_reportable', 'Draft or unreported invoices cannot have an e-way bill.');
        }

        $sellerGstin = $ctx->gstin;
        if (! $sellerGstin || ! Gstin::isValid($sellerGstin)) {
            $errors[] = $this->e('fromGstin', 'invalid_seller_gstin', 'The company GSTIN is missing or invalid.');
        }
        $buyerGstin = $doc['ctin'];
        if ($buyerGstin && ! Gstin::isValid($buyerGstin)) {
            $errors[] = $this->e('toGstin', 'invalid_buyer_gstin', 'The customer GSTIN is invalid.');
        }

        $mode = (string) ($transport['trans_mode'] ?? '1');
        if (! isset(config('gst_compliance.ewb.modes')[$mode])) {
            $errors[] = $this->e('transMode', 'invalid_mode', 'Transport mode must be 1 (road), 2 (rail), 3 (air) or 4 (ship).');
        }
        $distance = $transport['distance_km'] ?? null;
        if (! is_numeric($distance) || (int) $distance < 0 || (int) $distance > (int) config('gst_compliance.ewb.max_distance_km')) {
            $errors[] = $this->e('transDistance', 'invalid_distance', 'Distance must be 0 (auto) to '.config('gst_compliance.ewb.max_distance_km').' km.');
        }

        $vehicle = self::normaliseVehicle($transport['vehicle_no'] ?? '');
        $transporter = Gstin::normalize($transport['transporter_id'] ?? '');
        if ($vehicle !== '' && ! self::validVehicle($vehicle)) {
            $errors[] = $this->e('vehicleNo', 'invalid_vehicle', 'Vehicle number format is invalid (e.g. TN09AB1234).');
        }
        if ($transporter !== null && ! Gstin::isValid($transporter)) {
            $errors[] = $this->e('transporterId', 'invalid_transporter', 'Transporter ID must be a valid GSTIN.');
        }
        if ($vehicle === '' && $transporter === null) {
            $errors[] = $this->e('vehicleNo', 'transport_missing', 'Give a vehicle number (Part B) or a transporter ID.');
        }
        if ($mode !== '1' && $vehicle === '' && empty($transport['trans_doc_no'])) {
            $errors[] = $this->e('transDocNo', 'transport_document_missing', 'Rail/air/ship movements need the transport document number and date.');
        }

        $seller = $this->parties->party('company', $companyId, null);
        $buyer = $this->parties->party('customer', $companyId, (int) $doc['customer_id']);
        $sellerState = Gstin::stateCode($sellerGstin) ?: $ctx->stateCode;
        $buyerState = $buyerGstin ? Gstin::stateCode($buyerGstin) : ($doc['pos'] ?: null);
        $sellerPin = (int) preg_replace('/\D/', '', (string) ($seller['zip'] ?? ''));
        $buyerPin = (int) preg_replace('/\D/', '', (string) ($buyer['zip'] ?? ''));
        foreach ([['from', $sellerPin, $seller], ['to', $buyerPin, $buyer]] as [$side, $pin, $p]) {
            if ($pin < 100000 || $pin > 999999) {
                $errors[] = $this->e($side.'Pincode', 'invalid_pincode', ucfirst($side).' PIN code must be 6 digits.');
            }
            if (trim((string) ($p['street1'] ?? '')) === '' || mb_strlen(trim((string) ($p['city'] ?? ''))) < 3) {
                $errors[] = $this->e($side.'Addr1', 'missing_address', ucfirst($side).' address and place are required.');
            }
        }
        if (! $sellerState || ! Gstin::knownState($sellerState) || ! $buyerState || ! Gstin::knownState($buyerState)) {
            $errors[] = $this->e('toStateCode', 'invalid_state_code', 'Could not derive from/to state codes.');
        }

        // ---- goods lines only
        $intra = $doc['supply'] === 'INTRA';
        $items = [];
        $sum = ['taxable' => 0, 'cgst' => 0, 'sgst' => 0, 'igst' => 0, 'cess' => 0];
        $skippedServices = 0;
        foreach ($doc['lines'] as $l) {
            $hsn = preg_replace('/\s+/', '', (string) $l['hsn']);
            if (strpos($hsn, '99') === 0) {
                $skippedServices++;
                continue;
            }
            if (! preg_match('/^[0-9]{4,8}$/', $hsn)) {
                $errors[] = $this->e('itemList.hsnCode', 'invalid_hsn', 'HSN must be 4 to 8 digits for goods ("'.$l['description'].'").');
                continue;
            }
            $rate = (float) $l['rate'];
            $items[] = [
                'productName' => mb_substr((string) $l['description'], 0, 100),
                'productDesc' => mb_substr((string) $l['description'], 0, 100),
                'hsnCode' => (int) $hsn,
                'quantity' => round((float) $l['qty'], 3),
                'qtyUnit' => $l['uqc'] ?: 'OTH',
                'taxableAmount' => round($l['taxable'] / 100, 2),
                'sgstRate' => $intra ? $rate / 2 : 0,
                'cgstRate' => $intra ? $rate / 2 : 0,
                'igstRate' => $intra ? 0 : $rate,
                'cessRate' => 0,
            ];
            $sum['taxable'] += $l['taxable'];
            $sum['cgst'] += $l['camt'];
            $sum['sgst'] += $l['samt'];
            $sum['igst'] += $l['iamt'];
            $sum['cess'] += $l['csamt'];
        }
        if (! $items) {
            $errors[] = $this->e('itemList', 'no_goods', 'An e-way bill is for movement of goods; this invoice has no goods lines.');
        }
        if ($skippedServices) {
            $warnings[] = 'service_lines_left_out';
        }

        $total = (int) $doc['total'];
        if ($total < (int) config('gst_compliance.ewb.threshold')) {
            $warnings[] = 'below_threshold';
        }

        if ($errors) {
            throw new EInvoiceException($errors);
        }

        $payload = [
            'supplyType' => 'O', 'subSupplyType' => '1', 'docType' => 'INV',
            'docNo' => strtoupper(Gstr1Service::portalInvoiceNumber($doc['number'])), 'docDate' => date('d/m/Y', strtotime($doc['date'])),
            'fromGstin' => $sellerGstin, 'fromTrdName' => mb_substr((string) DB::table('companies')->where('id', $companyId)->value('name'), 0, 100),
            'fromAddr1' => mb_substr(trim($seller['street1']), 0, 120), 'fromPlace' => mb_substr(trim($seller['city']), 0, 50),
            'fromPincode' => $sellerPin, 'actFromStateCode' => (int) $sellerState, 'fromStateCode' => (int) $sellerState,
            'toGstin' => $buyerGstin ?: 'URP', 'toTrdName' => mb_substr((string) ($buyer['name'] ?? ''), 0, 100),
            'toAddr1' => mb_substr(trim($buyer['street1']), 0, 120), 'toPlace' => mb_substr(trim($buyer['city']), 0, 50),
            'toPincode' => $buyerPin, 'actToStateCode' => (int) $buyerState, 'toStateCode' => (int) ($doc['pos'] ?: $buyerState),
            'transactionType' => 1,
            'totalValue' => round($sum['taxable'] / 100, 2), 'cgstValue' => round($sum['cgst'] / 100, 2), 'sgstValue' => round($sum['sgst'] / 100, 2),
            'igstValue' => round($sum['igst'] / 100, 2), 'cessValue' => round($sum['cess'] / 100, 2), 'totInvValue' => round($total / 100, 2),
            'transporterId' => $transporter ?: '', 'transporterName' => (string) ($transport['transporter_name'] ?? ''),
            'transDocNo' => (string) ($transport['trans_doc_no'] ?? ''), 'transDocDate' => ! empty($transport['trans_doc_date']) ? date('d/m/Y', strtotime($transport['trans_doc_date'])) : '',
            'transMode' => $mode, 'transDistance' => (int) $distance,
            'vehicleNo' => $vehicle, 'vehicleType' => ($transport['vehicle_type'] ?? 'R') === 'O' ? 'O' : 'R',
            'itemList' => $items,
        ];

        return ['payload' => $payload, 'gstin' => $sellerGstin, 'warnings' => $warnings, 'distance_km' => (int) $distance,
            'vehicle_no' => $vehicle ?: null, 'transporter_id' => $transporter, 'trans_mode' => $mode];
    }

    private function e(string $field, string $code, string $message): array
    {
        return ['field' => $field, 'code' => $code, 'message' => $message];
    }
}
