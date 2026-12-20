<?php

namespace Crater\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BillPaymentRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        $company = $this->header('company');
        $isUpdate = $this->isMethod('PUT') || $this->isMethod('PATCH');

        $number = Rule::unique('bill_payments', 'payment_number')->where('company_id', $company);
        if ($isUpdate) {
            $number = $number->ignore($this->route('bill_payment'));
        }

        return [
            'bill_id' => [$isUpdate ? 'nullable' : 'required', Rule::exists('bills', 'id')->where('company_id', $company)],
            'amount' => [$isUpdate ? 'nullable' : 'required', 'integer', 'min:1'],
            'payment_date' => ['nullable', 'date'],
            'payment_number' => ['nullable', 'string', 'max:100', $number],
            'payment_method_id' => ['nullable', Rule::exists('payment_methods', 'id')->where('company_id', $company)],
            'account_id' => ['nullable', 'integer'],
            'reference' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string'],
        ];
    }
}
