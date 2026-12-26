<?php

namespace Crater\Http\Controllers\V1\Service;

use Crater\Models\Invoice;
use Crater\Models\Payment;
use Crater\Services\ServiceApi\ExternalRefGuard;
use Crater\Services\ServiceApi\GstInvoiceCalculator;
use Crater\Services\ServiceApi\InvoiceService;
use Crater\Services\ServiceApi\PaymentService;
use Crater\Services\ServiceApi\ServiceApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class InvoicesController extends ServiceController
{
    /** POST /invoices */
    public function store(Request $request, InvoiceService $invoices, ExternalRefGuard $guard)
    {
        $d = $this->validated($request->json()->all(), [
            'external_ref' => self::REF,
            'customer_ref' => self::REF,
            'invoice_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:invoice_date'],
            'currency' => ['required', 'string', 'size:3'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0', 'max:1000000'],
            'place_of_supply' => ['required', 'string', 'size:2', Rule::in(array_keys(config('gst.states')))],
            'reverse_charge' => ['nullable', Rule::in([false, 0, '0', 'false'])],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:2000'],
            'items.*.sac_hsn' => ['required', 'string', 'regex:/^[0-9A-Za-z]{2,20}$/'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:1000000', 'regex:/^\d+(\.\d{1,6})?$/'],
            'items.*.unit_price' => ['required', 'integer', 'min:0', 'max:'.GstInvoiceCalculator::MAX_TOTAL],
            'items.*.tax_rate_bp' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'taxes' => ['nullable', 'array', 'max:10'],
            'taxes.*.kind' => ['required', Rule::in(['CGST', 'SGST', 'IGST', 'NONE'])],
            'taxes.*.rate_bp' => ['required', 'integer', 'min:0', 'max:10000'],
            'taxes.*.amount' => ['required', 'integer', 'min:0', 'max:'.GstInvoiceCalculator::MAX_TOTAL],
            'sub_total' => ['required', 'integer', 'min:0', 'max:'.(2 * GstInvoiceCalculator::MAX_TOTAL)],
            'tax_total' => ['required', 'integer', 'min:0', 'max:'.(2 * GstInvoiceCalculator::MAX_TOTAL)],
            'total' => ['required', 'integer', 'min:0', 'max:'.(2 * GstInvoiceCalculator::MAX_TOTAL)],
            'notes' => ['nullable', 'string', 'max:2000'],
            'paid' => ['nullable', 'array'],
            'paid.amount' => ['required_with:paid', 'integer', 'min:1', 'max:'.(2 * GstInvoiceCalculator::MAX_TOTAL)],
            'paid.method' => ['required_with:paid', Rule::in(array_keys(PaymentService::METHODS))],
            'paid.gateway_payment_id' => ['required_with:paid', 'string', 'regex:/^[A-Za-z0-9:_.\-]{1,100}$/'],
            'paid.paid_at' => ['required_with:paid', 'date'],
        ]);

        $key = $request->attributes->get('service_key');
        if (! empty($d['paid']) && ! $key->hasScope('payments:write')) {
            throw new ServiceApiException(403, 'scope_missing', 'Recording the inline payment requires the scope payments:write.');
        }

        $companyId = $this->companyId($request);
        $userId = (int) $request->user()->id;
        $ref = $d['external_ref'];

        if (! empty($d['paid'])) {
            $paymentRef = 'hub:payment:'.$d['paid']['gateway_payment_id'];
            $taken = DB::table('service_api_documents')->where('company_id', $companyId)->where('external_ref', $paymentRef)->exists()
                || DB::table('payments')->where('company_id', $companyId)->where('external_ref', $paymentRef)->exists();
            $own = DB::table('service_api_documents')->where('company_id', $companyId)->where('external_ref', $ref)->exists();
            if ($taken && ! $own) {
                throw new ServiceApiException(409, 'external_ref_conflict', 'The payment reference was already used.', ['external_ref' => $paymentRef]);
            }
        }

        [$state, $id] = $guard->run($companyId, $ref, 'invoice', ExternalRefGuard::hash('invoice', $d), $this->keyId($request), function () use ($invoices, $companyId, $userId, $ref, $d) {
            $invoice = $invoices->create($companyId, $userId, $ref, $d);

            return $invoice->id;
        });

        return response()->json($this->invoiceJson(Invoice::findOrFail($id), $state === 'replayed'), $state === 'created' ? 201 : 200);
    }

    /** POST /invoices/{id}/payments */
    public function payment(Request $request, int $id, PaymentService $payments, ExternalRefGuard $guard)
    {
        $d = $this->validated($request->json()->all(), [
            'amount' => ['required', 'integer', 'min:1', 'max:'.(2 * GstInvoiceCalculator::MAX_TOTAL)],
            'method' => ['required', Rule::in(array_keys(PaymentService::METHODS))],
            'gateway_payment_id' => ['required', 'string', 'regex:/^[A-Za-z0-9:_.\-]{1,100}$/'],
            'paid_at' => ['required', 'date'],
            'external_ref' => ['nullable', 'string', 'regex:/^[A-Za-z0-9:_.\-]{1,120}$/'],
        ]);

        $companyId = $this->companyId($request);
        $userId = (int) $request->user()->id;
        $ref = $d['external_ref'] ?? 'hub:payment:'.$d['gateway_payment_id'];

        if (! Invoice::where('company_id', $companyId)->whereKey($id)->exists()) {
            throw new ServiceApiException(404, 'invoice_not_found', 'No such invoice.', ['invoice_id' => $id]);
        }

        [$state, $paymentId] = $guard->run($companyId, $ref, 'payment', ExternalRefGuard::hash('payment', PaymentService::fingerprint($id, $d)), $this->keyId($request),
            function () use ($payments, $companyId, $userId, $id, $ref, $d) {
                return $payments->create($companyId, $userId, $id, $ref, $d)->id;
            });

        $payment = Payment::findOrFail($paymentId);

        return response()->json($this->paymentJson($payment, $state === 'replayed') + [
            'invoice' => $this->invoiceJson(Invoice::findOrFail($payment->invoice_id), false),
        ], $state === 'created' ? 201 : 200);
    }
}
