<?php

namespace Crater\Http\Requests;

use Crater\Models\Address;
use Crater\Rules\GstinRule;
use Crater\Support\Gst\Gstin;
use Crater\Support\Gst\GstSchema;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class CustomerRequest extends FormRequest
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
        $rules = [
            'name' => [
                'required',
            ],
            'email' => [
                'email',
                'nullable',
                Rule::unique('customers')->where('company_id', $this->header('company'))
            ],
            'password' => [
                'nullable',
            ],
            'phone' => [
                'nullable',
            ],
            'company_name' => [
                'nullable',
            ],
            'contact_name' => [
                'nullable',
            ],
            'website' => [
                'nullable',
            ],
            'prefix' => [
                'nullable',
            ],
            'document_type' => [
                'nullable',
                'in:INVOICE,BILL_OF_SUPPLY',
            ],
            'contacts' => [
                'nullable',
                'array',
                'max:25',
            ],
            'contacts.*.name' => [
                'required',
                'string',
                'max:255',
            ],
            'contacts.*.email' => [
                'required',
                'email',
                'distinct:ignore_case',
            ],
            'contacts.*.phone' => [
                'nullable',
                'string',
                'max:50',
            ],
            'contacts.*.position' => [
                'nullable',
                'string',
                'max:100',
            ],
            'contacts.*.is_primary' => [
                'nullable',
                'boolean',
            ],
            'contacts.*.receive_emails' => [
                'nullable',
                'boolean',
            ],
            'enable_portal' => [

                'boolean'
            ],
            'currency_id' => [
                'nullable',
            ],
            'billing.name' => [
                'nullable',
            ],
            'billing.address_street_1' => [
                'nullable',
            ],
            'billing.address_street_2' => [
                'nullable',
            ],
            'billing.city' => [
                'nullable',
            ],
            'billing.state' => [
                'nullable',
            ],
            'billing.country_id' => [
                'nullable',
            ],
            'billing.zip' => [
                'nullable',
            ],
            'billing.phone' => [
                'nullable',
            ],
            'billing.fax' => [
                'nullable',
            ],
            'shipping.name' => [
                'nullable',
            ],
            'shipping.address_street_1' => [
                'nullable',
            ],
            'shipping.address_street_2' => [
                'nullable',
            ],
            'shipping.city' => [
                'nullable',
            ],
            'shipping.state' => [
                'nullable',
            ],
            'shipping.country_id' => [
                'nullable',
            ],
            'shipping.zip' => [
                'nullable',
            ],
            'shipping.phone' => [
                'nullable',
            ],
            'shipping.fax' => [
                'nullable',
            ]
        ];

        if (GstSchema::has('customers', 'gstin')) {
            $rules['gstin'] = ['nullable', new GstinRule()];
            $rules['state_code'] = ['nullable', 'string', 'size:2', Rule::in(array_merge(array_keys(config('gst.states')), array_keys(config('gst.legacy_state_codes'))))];
            $rules['gst_treatment'] = ['nullable', Rule::in(config('gst.treatments'))];
        }

        if ($this->isMethod('PUT') && $this->email != null) {
            $rules['email'] = [
                'email',
                'nullable',
                Rule::unique('customers')->where('company_id', $this->header('company'))->ignore($this->route('customer')->id),
            ];
        };

        return $rules;
    }

    public function getCustomerPayload()
    {
        $payload = $this->buildCustomerPayload();

        // A customer without a currency breaks PDFs and money formatting: default to the company currency on create.
        if ($this->isMethod('POST') && empty($payload['currency_id'])) {
            $payload['currency_id'] = \Crater\Models\CompanySetting::getSetting('currency', $this->header('company'));
        }

        return $payload;
    }

    private function buildCustomerPayload()
    {
        return collect($this->validated())
            ->only([
                'name',
                'email',
                'currency_id',
                'password',
                'phone',
                'prefix',
                'company_name',
                'contact_name',
                'website',
                'enable_portal',
                'estimate_prefix',
                'payment_prefix',
                'invoice_prefix',
                'document_type',
                'gstin',
                'state_code',
                'gst_treatment',
            ])
            ->reject(function ($value, $key) {
                return $key === 'document_type' && $value === null;
            })
            ->map(function ($value, $key) {
                return $key === 'gstin' ? Gstin::normalize($value) : $value;
            })
            ->merge([
                'creator_id' => $this->user()->id,
                'company_id' => $this->header('company'),
            ])
            ->toArray();
    }

    /**
     * Submitted contacts, or null when the client did not send the field.
     */
    public function getContacts()
    {
        return $this->has('contacts') ? ($this->validated()['contacts'] ?? []) : null;
    }

    public function getShippingAddress()
    {
        return collect($this->shipping)
            ->merge([
                'type' => Address::SHIPPING_TYPE
            ])
            ->toArray();
    }

    public function getBillingAddress()
    {
        return collect($this->billing)
            ->merge([
                'type' => Address::BILLING_TYPE
            ])
            ->toArray();
    }

    public function hasAddress(array $address)
    {
        $data = Arr::where($address, function ($value, $key) {
            return isset($value);
        });

        return $data;
    }
}
