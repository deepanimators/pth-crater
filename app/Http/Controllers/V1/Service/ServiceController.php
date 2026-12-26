<?php

namespace Crater\Http\Controllers\V1\Service;

use Crater\Http\Controllers\Controller;
use Crater\Models\Invoice;
use Crater\Models\SalesNote;
use Crater\Services\ServiceApi\ServiceApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** Shared helpers of the Hub <-> TUC Book service endpoints (contract v1). Errors are `{error, message, details}`. */
abstract class ServiceController extends Controller
{
    public const REF = ['required', 'string', 'regex:/^[A-Za-z0-9:_.\-]{1,120}$/'];

    protected function companyId(Request $request): int
    {
        return (int) $request->attributes->get('service_key')->company_id;
    }

    protected function keyId(Request $request): int
    {
        return (int) $request->attributes->get('service_key')->id;
    }

    protected function validated(array $input, array $rules): array
    {
        $v = Validator::make($input, $rules);

        if ($v->fails()) {
            throw new ServiceApiException(422, 'validation_failed', 'The request body is not valid.', ['errors' => $v->errors()->toArray()]);
        }

        return $v->validated();
    }

    protected function invoiceJson(Invoice $i, bool $replayed): array
    {
        return [
            'id' => (int) $i->id,
            'number' => $i->invoice_number,
            'status' => $i->status,
            'paid_status' => $i->paid_status,
            'sub_total' => (int) $i->sub_total,
            'tax_total' => (int) $i->tax,
            'total' => (int) $i->total,
            'due_amount' => (int) $i->due_amount,
            'pdf_path' => '/api/v1/service/documents/'.rawurlencode((string) $i->external_ref).'/pdf-link',
            'external_ref' => $i->external_ref,
            'replayed' => $replayed,
        ];
    }

    protected function noteJson(SalesNote $n, bool $replayed): array
    {
        return [
            'id' => (int) $n->id,
            'number' => $n->note_number,
            'status' => $n->status,
            'total' => (int) $n->total,
            'balance' => (int) $n->balance,
            'invoice_id' => (int) $n->invoice_id,
            'invoice_number' => $n->original_invoice_number,
            'pdf_path' => '/api/v1/service/documents/'.rawurlencode((string) $n->external_ref).'/pdf-link',
            'external_ref' => $n->external_ref,
            'replayed' => $replayed,
        ];
    }

    protected function paymentJson($p, bool $replayed): array
    {
        return [
            'id' => (int) $p->id,
            'number' => $p->payment_number,
            'invoice_id' => (int) $p->invoice_id,
            'amount' => (int) $p->amount,
            'external_ref' => $p->external_ref,
            'replayed' => $replayed,
        ];
    }
}
