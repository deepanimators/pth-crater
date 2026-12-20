<?php

namespace Crater\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class BillResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'vendor_id' => $this->vendor_id,
            'bill_number' => $this->bill_number,
            'sequence_number' => $this->sequence_number,
            'vendor_bill_number' => $this->vendor_bill_number,
            'bill_date' => $this->bill_date,
            'formatted_bill_date' => $this->formattedBillDate,
            'due_date' => $this->due_date,
            'formatted_due_date' => $this->formattedDueDate,
            'status' => $this->status,
            'paid_status' => $this->paid_status,
            'overdue' => $this->overdue,
            'tax_per_item' => $this->tax_per_item,
            'discount_per_item' => $this->discount_per_item,
            'discount_type' => $this->discount_type,
            'discount' => $this->discount,
            'discount_val' => $this->discount_val,
            'sub_total' => $this->sub_total,
            'tax' => $this->tax,
            'total' => $this->total,
            'due_amount' => $this->due_amount,
            'paid_amount' => (int) $this->total - (int) $this->due_amount,
            'exchange_rate' => $this->exchange_rate,
            'base_total' => $this->base_total,
            'base_due_amount' => $this->base_due_amount,
            'currency_id' => $this->currency_id,
            'notes' => $this->notes,
            'template_name' => $this->template_name,
            'unique_hash' => $this->unique_hash,
            'creator_id' => $this->creator_id,
            'vendor_estimate_id' => $this->vendor_estimate_id,
            'created_at' => $this->created_at,
            'vendor' => $this->when($this->relationLoaded('vendor') && $this->vendor, function () {
                return new VendorResource($this->vendor);
            }),
            'items' => $this->when($this->relationLoaded('items'), function () {
                return BillItemResource::collection($this->items);
            }),
            'taxes' => $this->when($this->relationLoaded('taxes'), function () {
                return BillTaxResource::collection($this->taxes);
            }),
            'payments' => $this->when($this->relationLoaded('payments'), function () {
                return BillPaymentResource::collection($this->payments);
            }),
            'currency' => $this->when($this->relationLoaded('currency') && $this->currency, function () {
                return new CurrencyResource($this->currency);
            }),
            'creator' => $this->when($this->relationLoaded('creator') && $this->creator, function () {
                return new UserResource($this->creator);
            }),
            'attachments' => $this->when($this->relationLoaded('media'), function () {
                return $this->getMedia('attachments')->map(function ($m) {
                    return ['id' => $m->id, 'name' => $m->file_name, 'size' => $m->size, 'mime_type' => $m->mime_type, 'url' => $m->getFullUrl()];
                })->values();
            }),
        ];
    }
}
