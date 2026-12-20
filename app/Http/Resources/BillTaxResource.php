<?php

namespace Crater\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class BillTaxResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'bill_id' => $this->bill_id,
            'bill_item_id' => $this->bill_item_id,
            'tax_type_id' => $this->tax_type_id,
            'name' => $this->name,
            'percent' => $this->percent,
            'compound_tax' => $this->compound_tax,
            'amount' => $this->amount,
            'itc_eligible' => (bool) $this->itc_eligible,
            'base_amount' => $this->base_amount,
            'tax_type' => $this->when($this->relationLoaded('taxType') && $this->taxType, function () {
                return new TaxTypeResource($this->taxType);
            }),
        ];
    }
}
