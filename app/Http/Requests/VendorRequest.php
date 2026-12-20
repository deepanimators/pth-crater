<?php

namespace Crater\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VendorRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    protected function prepareForValidation()
    {
        $merge = [];
        foreach (['gstin', 'pan'] as $key) {
            if ($this->filled($key)) {
                $merge[$key] = strtoupper(trim((string) $this->input($key)));
            }
        }
        if ($merge) {
            $this->merge($merge);
        }
    }

    public function rules()
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'website' => ['nullable', 'string', 'max:255'],
            'gstin' => ['nullable', 'regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/'],
            'pan' => ['nullable', 'regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/'],
            'currency_id' => ['nullable', 'integer'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'opening_balance' => ['nullable', 'numeric'],
            'opening_balance_date' => ['nullable', 'date'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
            'billing' => ['nullable', 'array'],
            'shipping' => ['nullable', 'array'],
            'billing.country_id' => ['nullable', 'integer'],
            'shipping.country_id' => ['nullable', 'integer'],
        ];
    }

    public function messages()
    {
        return [
            'gstin.regex' => 'Enter a valid 15-character GSTIN (for example 33ABCDE1234F1Z5).',
            'pan.regex' => 'Enter a valid 10-character PAN (for example ABCDE1234F).',
        ];
    }
}
