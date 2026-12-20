<?php

namespace Crater\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class VendorEstimateResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'vendor_id' => $this->vendor_id,
            'estimate_number' => $this->estimate_number,
            'sequence_number' => $this->sequence_number,
            'vendor_reference' => $this->vendor_reference,
            'estimate_date' => $this->estimate_date,
            'formatted_estimate_date' => $this->formattedEstimateDate,
            'expiry_date' => $this->expiry_date,
            'formatted_expiry_date' => $this->formattedExpiryDate,
            'status' => $this->status,
            'discount_type' => $this->discount_type,
            'discount' => $this->discount,
            'discount_val' => $this->discount_val,
            'sub_total' => $this->sub_total,
            'tax' => $this->tax,
            'total' => $this->total,
            'exchange_rate' => $this->exchange_rate,
            'currency_id' => $this->currency_id,
            'notes' => $this->notes,
            'converted_bill_id' => $this->converted_bill_id,
            'unique_hash' => $this->unique_hash,
            'created_at' => $this->created_at,
            'vendor' => $this->when($this->relationLoaded('vendor') && $this->vendor, function () {
                return new VendorResource($this->vendor);
            }),
            'items' => $this->when($this->relationLoaded('items'), function () {
                return $this->items->map(function ($i) {
                    return [
                        'id' => $i->id, 'item_id' => $i->item_id, 'expense_category_id' => $i->expense_category_id,
                        'name' => $i->name, 'description' => $i->description, 'unit_name' => $i->unit_name,
                        'quantity' => $i->quantity, 'price' => $i->price, 'total' => $i->total, 'tax' => $i->tax,
                        'taxes' => $i->taxes ?: [],
                    ];
                });
            }),
            'currency' => $this->when($this->relationLoaded('currency') && $this->currency, function () {
                return new CurrencyResource($this->currency);
            }),
        ];
    }
}
