<?php

namespace Crater\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class VendorResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'contact_name' => $this->contact_name,
            'company_name' => $this->company_name,
            'email' => $this->email,
            'phone' => $this->phone,
            'website' => $this->website,
            'gstin' => $this->gstin,
            'pan' => $this->pan,
            'currency_id' => $this->currency_id,
            'payment_terms_days' => $this->payment_terms_days,
            'opening_balance' => $this->opening_balance,
            'opening_balance_date' => $this->opening_balance_date,
            'is_active' => (bool) $this->is_active,
            'notes' => $this->notes,
            'company_id' => $this->company_id,
            'creator_id' => $this->creator_id,
            // aggregates are present on list queries only
            'due_amount' => $this->when(isset($this->attributes['due_amount']), function () {
                return (int) $this->attributes['due_amount'];
            }),
            'total_billed' => $this->when(isset($this->attributes['total_billed']), function () {
                return (int) $this->attributes['total_billed'];
            }),
            'billing' => $this->when($this->relationLoaded('billingAddress') && $this->billingAddress, function () {
                return new VendorAddressResource($this->billingAddress);
            }),
            'shipping' => $this->when($this->relationLoaded('shippingAddress') && $this->shippingAddress, function () {
                return new VendorAddressResource($this->shippingAddress);
            }),
            'currency' => $this->when($this->relationLoaded('currency') && $this->currency, function () {
                return new CurrencyResource($this->currency);
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
