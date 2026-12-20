<?php

namespace Crater\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class JournalEntryResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'entry_date' => $this->entry_date ? $this->entry_date->format('Y-m-d') : null,
            'number' => $this->number,
            'memo' => $this->memo,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'status' => $this->status,
            'reverses_entry_id' => $this->reverses_entry_id,
            'creator_id' => $this->creator_id,
            'total_debit' => (int) $this->total_debit,
            'total_credit' => (int) $this->total_credit,
            'lines' => JournalLineResource::collection($this->whenLoaded('lines')),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
