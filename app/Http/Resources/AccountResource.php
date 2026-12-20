<?php

namespace Crater\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class AccountResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'parent_id' => $this->parent_id,
            'code' => $this->code,
            'name' => $this->name,
            'type' => $this->type,
            'subtype' => $this->subtype,
            'is_system' => (bool) $this->is_system,
            'is_active' => (bool) $this->is_active,
            'description' => $this->description,
            'parent' => $this->when($this->relationLoaded('parent') && $this->parent, function () {
                return ['id' => $this->parent->id, 'code' => $this->parent->code, 'name' => $this->parent->name];
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
