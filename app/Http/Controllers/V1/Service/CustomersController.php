<?php

namespace Crater\Http\Controllers\V1\Service;

use Crater\Services\ServiceApi\CustomerService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CustomersController extends ServiceController
{
    /** PUT /customers/by-ref/{external_ref} */
    public function upsert(Request $request, string $external_ref, CustomerService $customers)
    {
        $d = $this->validated($request->json()->all() + ['external_ref' => $external_ref], [
            'external_ref' => self::REF,
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:191'],
            'phone' => ['nullable', 'string', 'max:40'],
            'gstin' => ['nullable', 'string', 'max:20'],
            'state_code' => ['nullable', 'string', 'size:2'],
            'gst_treatment' => ['nullable', Rule::in(config('gst.treatments'))],
            'document_type' => ['required', Rule::in(['INVOICE', 'BILL_OF_SUPPLY'])],
            'currency' => ['required', 'string', 'size:3'],
            'billing' => ['nullable', 'array'],
            'billing.address_1' => ['nullable', 'string', 'max:255'],
            'billing.address_2' => ['nullable', 'string', 'max:255'],
            'billing.city' => ['nullable', 'string', 'max:100'],
            'billing.state' => ['nullable', 'string', 'max:100'],
            'billing.zip' => ['nullable', 'string', 'max:20'],
            'billing.country_code' => ['nullable', 'string', 'size:2'],
        ]);

        [$customer, $created] = $customers->upsert($this->companyId($request), $request->user()->id, $external_ref, $d);

        return response()->json(['id' => (int) $customer->id, 'external_ref' => $customer->external_ref, 'created' => $created], $created ? 201 : 200);
    }
}
