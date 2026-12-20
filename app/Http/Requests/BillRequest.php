<?php

namespace Crater\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BillRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        $company = $this->header('company');

        $number = Rule::unique('bills', 'bill_number')->where('company_id', $company);
        if ($this->isMethod('PUT') || $this->isMethod('PATCH')) {
            $number = $number->ignore($this->route('bill'));
        }

        return [
            'vendor_id' => ['required', Rule::exists('vendors', 'id')->where('company_id', $company)],
            'bill_number' => ['nullable', 'string', 'max:100', $number],
            'vendor_bill_number' => ['nullable', 'string', 'max:100'],
            'bill_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:bill_date'],
            'discount_type' => ['nullable', Rule::in(['fixed', 'percentage'])],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'tax_per_item' => ['nullable', Rule::in(['YES', 'NO'])],
            'currency_id' => ['nullable', 'integer'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string'],
            'receive' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.price' => ['required', 'numeric', 'min:0'],
            'items.*.discount_type' => ['nullable', Rule::in(['fixed', 'percentage'])],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.expense_category_id' => ['nullable', Rule::exists('expense_categories', 'id')->where('company_id', $company)],
            'items.*.account_id' => ['nullable', Rule::exists('accounts', 'id')->where('company_id', $company)],
            'items.*.taxes' => ['nullable', 'array'],
            'taxes' => ['nullable', 'array'],
        ];
    }
}
