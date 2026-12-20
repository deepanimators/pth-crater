<?php

namespace Crater\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class BillItemResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'bill_id' => $this->bill_id,
            'item_id' => $this->item_id,
            'expense_category_id' => $this->expense_category_id,
            'account_id' => $this->account_id,
            'name' => $this->name,
            'description' => $this->description,
            'unit_name' => $this->unit_name,
            'quantity' => $this->quantity,
            'price' => $this->price,
            'discount_type' => $this->discount_type,
            'discount' => $this->discount,
            'discount_val' => $this->discount_val,
            'tax' => $this->tax,
            'total' => $this->total,
            'exchange_rate' => $this->exchange_rate,
            'base_price' => $this->base_price,
            'base_total' => $this->base_total,
            'taxes' => $this->when($this->relationLoaded('taxes'), function () {
                return BillTaxResource::collection($this->taxes);
            }),
        ];
    }
}
