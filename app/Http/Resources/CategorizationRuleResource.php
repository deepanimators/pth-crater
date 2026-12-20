<?php

namespace Crater\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class CategorizationRuleResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'match_type' => $this->match_type,
            'pattern' => $this->pattern,
            'direction' => $this->direction,
            'account_id' => $this->account_id,
            'account' => $this->when($this->relationLoaded('account') && $this->account, function () {
                return ['id' => $this->account->id, 'code' => $this->account->code, 'name' => $this->account->name];
            }),
            'priority' => (int) $this->priority,
            'is_active' => (bool) $this->is_active,
            'times_applied' => (int) $this->times_applied,
            'created_at' => $this->created_at,
        ];
    }
}
