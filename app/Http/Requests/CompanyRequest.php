<?php

namespace Crater\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CompanyRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'name' => [
                'required',
                Rule::unique('companies')->ignore($this->header('company'), 'id'),
            ],
            'slug' => [
                'nullable',
                // the slug is part of the public customer-portal URL: it must identify one company only
                Rule::unique('companies', 'slug')->ignore($this->header('company'), 'id'),
            ],
            'address.country_id' => [
                'required',
            ],
        ];
    }

    public function getCompanyPayload()
    {
        $payload = collect($this->validated())
            ->only([
                'name',
                'slug'
            ])
            ->toArray();

        // a slug is the customer-portal URL of a tenant: one already used by another company is ignored
        if (! empty($payload['slug'])
            && \Crater\Models\Company::where('slug', $payload['slug'])->where('id', '<>', $this->header('company'))->exists()) {
            unset($payload['slug']);
        }

        return $payload;
    }
}
