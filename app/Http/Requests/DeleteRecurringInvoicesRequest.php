<?php

namespace Crater\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DeleteRecurringInvoicesRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    /**
     * Every id must be a recurring invoice of the caller's company (a foreign id answers 422, never deletes).
     */
    public function rules()
    {
        return [
            'ids' => [
                'required',
                'array',
            ],
            'ids.*' => [
                'required',
                Rule::exists('recurring_invoices', 'id')->where('company_id', $this->header('company')),
            ],
        ];
    }
}
