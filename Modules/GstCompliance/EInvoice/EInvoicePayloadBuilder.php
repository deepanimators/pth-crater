<?php

namespace Modules\GstCompliance\EInvoice;

use Crater\Services\Gst\GstContext;
use Crater\Services\Gst\GstSalesReader;
use Crater\Services\Gst\Gstr1Service;
use Crater\Support\Gst\Gstin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Builds the NIC IRP e-invoice JSON (schema INV-1.1) for ONE invoice of ONE company, from the same normalised GST lines the
 * GSTR-1 report uses (so e-invoice, GSTR-1 and ledger agree). Pure read: nothing is written.
 *
 * Scope (by design): B2B tax invoices of registered recipients. Not e-invoiced: Bill of Supply, drafts, B2C, exports, SEZ
 * (SupTyp SEZWP/SEZWOP/EXPWP/EXPWOP need extra shipping/export blocks), credit/debit notes (separate document types).
 * Money is converted from minor units to rupees with 2 decimals; the IRP tolerates +/- 1 rupee between line and total values.
 *
 * Field names / lengths follow the public INV-1.1 schema as understood by the authors. UNVERIFIED against the live IRP
 * sandbox: every limit below is checked in docs/enterprise-platform/16-gst-compliance.md.
 */
class EInvoicePayloadBuilder
{
    /** Allowed difference (minor units) between line-derived and stated values. */
    private const TOLERANCE = 100;

    /**
     * @return array{payload:array,gstin:string,invoice_number:string,warnings:string[]}
     *
     * @throws EInvoiceException when the invoice is not eligible or incomplete (all problems listed together)
     */
    public function build(int $companyId, int $invoiceId): array
    {
        $inv = DB::table('invoices')->where('company_id', $companyId)->where('id', $invoiceId)->first();
        if (! $inv) {
            throw EInvoiceException::one('invoice', 'invoice_not_found', 'Invoice not found.');
        }

        $errors = [];
        $warnings = [];

        $gstin = $this->invoiceGstin($companyId, $invoiceId);
        $ctx = GstContext::for($companyId, $gstin);
        $sellerGstin = $ctx->gstin;

        if ($inv->status === 'DRAFT') {
            $errors[] = $this->e('status', 'invoice_is_draft', 'Draft invoices cannot be e-invoiced.');
        }
        if (strpos((string) $inv->invoice_number, 'BOS-') === 0) {
            $errors[] = $this->e('invoice_number', 'bill_of_supply_excluded', 'A Bill of Supply is not an e-invoice document.');
        }

        $rows = (new GstSalesReader($ctx))->invoices($inv->invoice_date, $inv->invoice_date);
        $doc = null;
        foreach ($rows as $r) {
            if ($r['id'] === $invoiceId) {
                $doc = $r;
            }
        }
        if (! $doc) {
            // draft / outside the reader's filters: report what we already know and stop
            throw new EInvoiceException($errors ?: [$this->e('invoice', 'invoice_not_reportable', 'The invoice is not part of the GST sales data.')]);
        }

        if ($doc['bill_of_supply'] && ! in_array('bill_of_supply_excluded', array_column($errors, 'code'), true)) {
            $errors[] = $this->e('customer', 'bill_of_supply_excluded', 'A Bill of Supply is not an e-invoice document.');
        }
        if ($doc['category'] !== 'B2B') {
            $errors[] = $this->e('customer', 'not_b2b', 'E-invoicing applies to B2B supplies to registered recipients only (category: '.$doc['category'].').');
        }
        if ($doc['treatment'] === 'SEZ') {
            $errors[] = $this->e('customer.gst_treatment', 'sez_not_supported', 'SEZ supplies need the SEZ supply types (not supported yet).');
        }
        if (! $sellerGstin || ! Gstin::isValid($sellerGstin)) {
            $errors[] = $this->e('SellerDtls.Gstin', 'invalid_seller_gstin', 'The company GSTIN is missing or invalid.');
        }
        if (! $doc['ctin'] || ! Gstin::isValid($doc['ctin'])) {
            $errors[] = $this->e('BuyerDtls.Gstin', 'invalid_buyer_gstin', 'The customer GSTIN is missing or invalid.');
        }
        if ($sellerGstin && $doc['ctin'] && $sellerGstin === $doc['ctin']) {
            $errors[] = $this->e('BuyerDtls.Gstin', 'same_buyer_seller', 'Buyer and seller GSTIN are the same.');
        }

        $docNo = Gstr1Service::portalInvoiceNumber($doc['number']);
        $docNo = strtoupper($docNo);
        if (! preg_match('/^[A-Z1-9][A-Z0-9\/-]{0,15}$/', $docNo)) {
            $errors[] = $this->e('DocDtls.No', 'invalid_document_number', 'The invoice number must start with a letter or 1-9, use only letters, digits, "/" and "-", and be at most 16 characters.');
        }
        if ($docNo !== strtoupper($doc['number'])) {
            $warnings[] = 'invoice_number_shortened_for_irp';
        }

        $seller = $this->party('company', $companyId, null);
        $buyer = $this->party('customer', $companyId, (int) $doc['customer_id']);
        $sellerName = (string) DB::table('companies')->where('id', $companyId)->value('name');

        $sellerBlock = $this->partyBlock('SellerDtls', $sellerGstin, $sellerName, $seller, Gstin::stateCode($sellerGstin) ?: $ctx->stateCode, $errors);
        $buyerBlock = $this->partyBlock('BuyerDtls', $doc['ctin'], $buyer['name'] ?? '', $buyer, Gstin::stateCode($doc['ctin']), $errors);

        $pos = $doc['pos'];
        if (! $pos || ! Gstin::knownState($pos)) {
            $errors[] = $this->e('BuyerDtls.Pos', 'invalid_place_of_supply', 'Place of supply is missing or not a valid state code.');
        } else {
            $buyerBlock['Pos'] = $pos;
        }

        // ------------------------------------------------------------ items
        $raw = DB::table('invoice_items')->where('invoice_id', $invoiceId)->orderBy('id')->get();
        $lines = $doc['lines'];
        if (count($raw) !== count($lines) || ! $lines) {
            $errors[] = $this->e('ItemList', 'no_items', 'The invoice has no line items.');
        }

        // the legal split follows supplier state vs place of supply, not what was charged (a wrong charge is an error below)
        $sellerState = Gstin::stateCode($sellerGstin) ?: $ctx->stateCode;
        $intra = $sellerState && $pos ? $sellerState === $pos : $doc['supply'] === 'INTRA';
        $items = [];
        $sum = ['ass' => 0, 'cgst' => 0, 'sgst' => 0, 'igst' => 0, 'ces' => 0, 'item' => 0];

        foreach ($lines as $i => $l) {
            $n = $i + 1;
            $hsn = preg_replace('/\s+/', '', (string) $l['hsn']);
            if (! preg_match('/^[0-9]{4,8}$/', $hsn)) {
                $errors[] = $this->e("ItemList[$n].HsnCd", 'invalid_hsn', 'HSN/SAC must be 4 to 8 digits (line '.$n.').');
            }
            if ($l['other_tax'] !== 0) {
                $errors[] = $this->e("ItemList[$n]", 'non_gst_tax', 'A non-GST tax is present on line '.$n.'; the IRP only accepts GST and cess.');
            }
            if ($intra && $l['iamt'] !== 0) {
                $errors[] = $this->e("ItemList[$n].IgstAmt", 'igst_on_intra_state', 'IGST charged on an intra-state supply (line '.$n.').');
            }
            if (! $intra && ($l['camt'] !== 0 || $l['samt'] !== 0)) {
                $errors[] = $this->e("ItemList[$n].CgstAmt", 'split_tax_on_inter_state', 'CGST/SGST charged on an inter-state supply (line '.$n.').');
            }
            if ($intra && $l['camt'] !== $l['samt']) {
                $errors[] = $this->e("ItemList[$n].SgstAmt", 'cgst_sgst_differ', 'CGST and SGST amounts differ (line '.$n.').');
            }
            $rate = (float) $l['rate'];
            $taxSum = $l['iamt'] + $l['camt'] + $l['samt'];
            if (abs($taxSum - (int) round($l['taxable'] * $rate / 100)) > self::TOLERANCE) {
                $errors[] = $this->e("ItemList[$n].GstRt", 'tax_amount_mismatch', 'The tax amount does not match the rate and taxable value (line '.$n.').');
            }

            $r = $raw[$i] ?? null;
            $qty = $r ? (float) $r->quantity : (float) $l['qty'];
            $price = $r ? (int) $r->price : 0;
            $gross = (int) round($qty * $price);
            $discount = max(0, $gross - $l['taxable']);
            $gross = $l['taxable'] + $discount; // keep AssAmt = TotAmt - Discount exact

            $itemVal = $l['taxable'] + $taxSum + $l['csamt'];
            $name = trim((string) $l['description']);
            if ($name === '') {
                $errors[] = $this->e("ItemList[$n].PrdDesc", 'missing_description', 'Line '.$n.' has no description.');
            }

            $items[] = [
                'SlNo' => (string) $n,
                'PrdDesc' => mb_substr($name, 0, 300),
                'IsServc' => strpos($hsn, '99') === 0 ? 'Y' : 'N',
                'HsnCd' => $hsn,
                'Qty' => round($qty, 3),
                'Unit' => $l['uqc'] ?: 'OTH',
                'UnitPrice' => round($price / 100, 3),
                'TotAmt' => $this->r($gross),
                'Discount' => $this->r($discount),
                'AssAmt' => $this->r($l['taxable']),
                'GstRt' => $rate,
                'IgstAmt' => $this->r($l['iamt']),
                'CgstAmt' => $this->r($l['camt']),
                'SgstAmt' => $this->r($l['samt']),
                'CesRt' => 0,
                'CesAmt' => $this->r($l['csamt']),
                'TotItemVal' => $this->r($itemVal),
            ];

            $sum['ass'] += $l['taxable'];
            $sum['cgst'] += $l['camt'];
            $sum['sgst'] += $l['samt'];
            $sum['igst'] += $l['iamt'];
            $sum['ces'] += $l['csamt'];
            $sum['item'] += $itemVal;
        }

        $total = (int) $doc['total'];
        $round = $total - $sum['item'];
        if (abs($round) > self::TOLERANCE) {
            $errors[] = $this->e('ValDtls.TotInvVal', 'total_mismatch', 'The invoice total differs from the sum of the lines by more than 1 rupee; check discounts and non-GST charges.');
        }
        if ($total <= 0) {
            $errors[] = $this->e('ValDtls.TotInvVal', 'invalid_total', 'The invoice total must be greater than zero.');
        }

        if ($errors) {
            throw new EInvoiceException($errors);
        }

        $payload = [
            'Version' => '1.1',
            'TranDtls' => ['TaxSch' => 'GST', 'SupTyp' => 'B2B', 'RegRev' => $doc['reverse_charge'] ? 'Y' : 'N', 'IgstOnIntra' => 'N'],
            'DocDtls' => ['Typ' => 'INV', 'No' => $docNo, 'Dt' => date('d/m/Y', strtotime($doc['date']))],
            'SellerDtls' => $sellerBlock,
            'BuyerDtls' => $buyerBlock,
            'ItemList' => $items,
            'ValDtls' => [
                'AssVal' => $this->r($sum['ass']), 'CgstVal' => $this->r($sum['cgst']), 'SgstVal' => $this->r($sum['sgst']),
                'IgstVal' => $this->r($sum['igst']), 'CesVal' => $this->r($sum['ces']), 'Discount' => 0, 'OthChrg' => 0,
                'RndOffAmt' => $this->r($round), 'TotInvVal' => $this->r($total),
            ],
        ];

        return ['payload' => $payload, 'gstin' => $sellerGstin, 'invoice_number' => $doc['number'], 'warnings' => $warnings];
    }

    // ------------------------------------------------------------------ helpers

    private function r(int $minor): float
    {
        return round($minor / 100, 2);
    }

    private function e(string $field, string $code, string $message): array
    {
        return ['field' => $field, 'code' => $code, 'message' => $message];
    }

    private function partyBlock(string $field, ?string $gstin, string $name, array $p, ?string $state, array &$errors): array
    {
        $name = trim($name);
        $addr1 = trim((string) ($p['street1'] ?? ''));
        $loc = trim((string) ($p['city'] ?? ''));
        $pin = preg_replace('/\D/', '', (string) ($p['zip'] ?? ''));

        if (mb_strlen($name) < 3) {
            $errors[] = $this->e("$field.LglNm", 'missing_name', 'Legal name must be at least 3 characters.');
        }
        if ($addr1 === '' || mb_strlen($addr1) < 1) {
            $errors[] = $this->e("$field.Addr1", 'missing_address', 'Address line 1 is required.');
        }
        if (mb_strlen($loc) < 3) {
            $errors[] = $this->e("$field.Loc", 'missing_location', 'City / location must be at least 3 characters.');
        }
        if (! preg_match('/^[1-9][0-9]{5}$/', $pin)) {
            $errors[] = $this->e("$field.Pin", 'invalid_pincode', 'PIN code must be 6 digits.');
        }
        if (! $state || ! Gstin::knownState($state)) {
            $errors[] = $this->e("$field.Stcd", 'invalid_state_code', 'State code could not be derived from the GSTIN.');
        }

        $block = ['Gstin' => $gstin, 'LglNm' => mb_substr($name, 0, 100), 'Addr1' => mb_substr($addr1, 0, 100)];
        if (! empty($p['street2'])) {
            $block['Addr2'] = mb_substr(trim($p['street2']), 0, 100);
        }
        $block['Loc'] = mb_substr($loc, 0, 50);
        $block['Pin'] = (int) $pin;
        $block['Stcd'] = (string) $state;

        return $block;
    }

    /** @return array{name:?string,street1:?string,street2:?string,city:?string,zip:?string} */
    public function party(string $kind, int $companyId, ?int $customerId): array
    {
        if ($kind === 'company') {
            $a = DB::table('addresses')->where('company_id', $companyId)->whereNull('customer_id')->orderBy('id')->first();
        } else {
            $c = DB::table('customers')->where('company_id', $companyId)->where('id', $customerId)->first();
            $a = DB::table('addresses')->where('customer_id', $customerId)->where('type', 'billing')->orderBy('id')->first();

            return ['name' => $c ? ($c->company_name ?: $c->name) : null] + $this->addr($a);
        }

        return ['name' => null] + $this->addr($a);
    }

    private function addr($a): array
    {
        return ['street1' => $a->address_street_1 ?? null, 'street2' => $a->address_street_2 ?? null, 'city' => $a->city ?? null, 'zip' => $a->zip ?? null];
    }

    /** The "GST No" the invoice was issued under (custom field), when the company has several GSTINs. */
    private function invoiceGstin(int $companyId, int $invoiceId): ?string
    {
        try {
            if (! Schema::hasTable('custom_field_values') || ! Schema::hasTable('custom_fields')) {
                return null;
            }

            return Gstin::normalize(DB::table('custom_field_values')
                ->join('custom_fields', 'custom_fields.id', '=', 'custom_field_values.custom_field_id')
                ->where('custom_fields.company_id', $companyId)->where('custom_fields.slug', 'CUSTOM_INVOICE_GST_NO')
                ->where('custom_field_values.custom_field_valuable_type', 'Crater\\Models\\Invoice')
                ->where('custom_field_values.custom_field_valuable_id', $invoiceId)->value('custom_field_values.string_answer'));
        } catch (\Throwable $e) {
            return null;
        }
    }
}
