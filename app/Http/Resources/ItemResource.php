<?php

namespace Crater\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class ItemResource extends JsonResource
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
            'description' => $this->description,
            'price' => $this->price,
            'unit_id' => $this->unit_id,
            'company_id' => $this->company_id,
            'creator_id' => $this->creator_id,
            'currency_id' => $this->currency_id,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'tax_per_item' => $this->tax_per_item,
            'formatted_created_at' => $this->formattedCreatedAt,
            'unit' => $this->when($this->unit, function () {
                return new UnitResource($this->unit);
            }),
            'company' => $this->when($this->company_id, function () {
                return new CompanySummaryResource(\Crater\Models\Company::findCached($this->company_id));
            }),
            'taxes' => $this->when($this->taxes->isNotEmpty(), function () {
                return TaxResource::collection($this->taxes);
            }),
            'currency' => $this->when($this->currency, function () {
                return new CurrencyResource($this->currency);
            }),
        ];
    }
}
