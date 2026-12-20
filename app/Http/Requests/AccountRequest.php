<?php

namespace Crater\Http\Requests;

use Crater\Models\Account;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AccountRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        $companyId = (int) $this->header('company');
        $accountId = $this->route('account');

        $rules = [
            'code' => [
                'required',
                'string',
                'max:20',
                'regex:/^[A-Za-z0-9._-]+$/',
                Rule::unique('accounts', 'code')->where('company_id', $companyId)->ignore($accountId),
            ],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(Account::TYPES)],
            'subtype' => ['nullable', 'string', 'max:40'],
            'parent_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId)],
            'is_active' => ['nullable', 'boolean'],
            'description' => ['nullable', 'string', 'max:2000'],
        ];

        if ($this->isMethod('PUT') || $this->isMethod('PATCH')) {
            // partial updates keep the current value for fields that are not sent
            foreach (['code', 'name', 'type'] as $field) {
                array_unshift($rules[$field], 'sometimes');
            }
        }

        return $rules;
    }

    public function messages()
    {
        return [
            'code.unique' => 'This account code is already used in your chart of accounts.',
            'code.regex' => 'Account codes may only contain letters, numbers, dots, dashes and underscores.',
        ];
    }
}
