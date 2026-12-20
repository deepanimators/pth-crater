<?php

namespace Crater\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class CustomerResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'contact_name' => $this->contact_name,
            'company_name' => $this->company_name,
            'website' => $this->website,
            'enable_portal' => $this->enable_portal,
            'password_added' => $this->password ? true : false,
            'currency_id' => $this->currency_id,
            'company_id' => $this->company_id,
            'facebook_id' => $this->facebook_id,
            'google_id' => $this->google_id,
            'github_id' => $this->github_id,
            'created_at' => $this->created_at,
            'formatted_created_at' => $this->formattedCreatedAt,
            'updated_at' => $this->updated_at,
            'avatar' => $this->avatar,
            'due_amount' => $this->due_amount,
            'base_due_amount' => $this->base_due_amount,
            'prefix' => $this->prefix,
            'document_type' => $this->document_type,
            'billing' => $this->when($this->billingAddress, function () {
                return new AddressResource($this->billingAddress);
            }),
            'shipping' => $this->when($this->shippingAddress, function () {
                return new AddressResource($this->shippingAddress);
            }),
            'contacts' => $this->when($this->relationLoaded('contacts'), function () {
                return $this->contacts->map(function ($c) {
                    return $c->only(['id', 'name', 'email', 'phone', 'position', 'is_primary', 'receive_emails']);
                })->values();
            }),
            'fields' => $this->when($this->fields->isNotEmpty(), function () {
                return CustomFieldValueResource::collection($this->fields);
            }),
            'company' => $this->when($this->company_id, function () {
                return new CompanySummaryResource(\Crater\Models\Company::findCached($this->company_id));
            }),
            'currency' => $this->when($this->currency, function () {
                return new CurrencyResource($this->currency);
            }),
        ];
    }
}
