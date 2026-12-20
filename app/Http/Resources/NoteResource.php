<?php

namespace Crater\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class NoteResource extends JsonResource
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
            'type' => $this->type,
            'name' => $this->name,
            'notes' => $this->notes,
            'company' => $this->when($this->company_id, function () {
                return new CompanySummaryResource(\Crater\Models\Company::findCached($this->company_id));
            }),
        ];
    }
}
