<?php

namespace Crater\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VendorEstimateRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        $company = $this->header('company');

        $number = Rule::unique('vendor_estimates', 'estimate_number')->where('company_id', $company);
        if ($this->isMethod('PUT') || $this->isMethod('PATCH')) {
            $number = $number->ignore($this->route('vendor_estimate'));
        }

        return [
            'vendor_id' => ['required', Rule::exists('vendors', 'id')->where('company_id', $company)],
            'estimate_number' => ['nullable', 'string', 'max:100', $number],
            'vendor_reference' => ['nullable', 'string', 'max:100'],
            'estimate_date' => ['required', 'date'],
            'expiry_date' => ['nullable', 'date', 'after_or_equal:estimate_date'],
            'status' => ['nullable', Rule::in(['DRAFT', 'RECEIVED', 'ACCEPTED', 'REJECTED'])],
            'discount_type' => ['nullable', Rule::in(['fixed', 'percentage'])],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'currency_id' => ['nullable', 'integer'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.price' => ['required', 'numeric', 'min:0'],
            'items.*.taxes' => ['nullable', 'array'],
        ];
    }
}
