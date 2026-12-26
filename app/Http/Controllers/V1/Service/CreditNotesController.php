<?php

namespace Crater\Http\Controllers\V1\Service;

use Crater\Models\SalesNote;
use Crater\Services\ServiceApi\CreditNoteService;
use Crater\Services\ServiceApi\ExternalRefGuard;
use Crater\Services\ServiceApi\GstInvoiceCalculator;
use Crater\Services\ServiceApi\PaymentService;
use Crater\Services\ServiceApi\ServiceApiException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CreditNotesController extends ServiceController
{
    /** POST /credit-notes */
    public function store(Request $request, CreditNoteService $notes, ExternalRefGuard $guard)
    {
        $body = $request->json()->all();

        $d = $this->validated($body, [
            'external_ref' => self::REF,
            'invoice_ref' => self::REF,
            'amount' => ['nullable', 'integer', 'min:1', 'max:'.GstInvoiceCalculator::MAX_TOTAL],
            'items' => ['nullable', 'array', 'min:1', 'max:100'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:2000'],
            'items.*.sac_hsn' => ['nullable', 'string', 'regex:/^[0-9A-Za-z]{2,20}$/'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'items.*.unit_price' => ['required', 'integer', 'min:0', 'max:'.GstInvoiceCalculator::MAX_TOTAL],
            'items.*.tax_rate_bp' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'reason_code' => ['required', Rule::in(array_keys(CreditNoteService::REASONS))],
            'reason' => ['nullable', 'string', 'max:450'],
            'refund' => ['nullable', 'array'],
            'refund.amount' => ['required_with:refund', 'integer', 'min:1', 'max:'.GstInvoiceCalculator::MAX_TOTAL],
            'refund.method' => ['required_with:refund', Rule::in(array_keys(PaymentService::METHODS))],
            'refund.gateway_refund_id' => ['required_with:refund', 'string', 'regex:/^[A-Za-z0-9:_.\-]{1,100}$/'],
            'refund.refunded_at' => ['required_with:refund', 'date'],
        ]);

        if (empty($d['amount']) === empty($d['items'])) {
            throw new ServiceApiException(422, 'validation_failed', 'Send exactly one of amount (tax-inclusive total) or items[].', ['errors' => ['amount' => ['Send either amount or items.']]]);
        }

        $companyId = $this->companyId($request);
        $userId = (int) $request->user()->id;
        $ref = $d['external_ref'];

        [$state, $id] = $guard->run($companyId, $ref, 'credit_note', ExternalRefGuard::hash('credit_note', $d), $this->keyId($request), function () use ($notes, $companyId, $userId, $ref, $d) {
            return $notes->create($companyId, $userId, $ref, $d)->id;
        });

        return response()->json($this->noteJson(SalesNote::findOrFail($id), $state === 'replayed'), $state === 'created' ? 201 : 200);
    }
}
