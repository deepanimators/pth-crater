<?php

namespace Crater\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class AuditLogResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'user_id' => $this->user_id,
            'user_name' => $this->user_name,
            'event' => $this->event,
            'auditable_type' => $this->auditable_type,
            'auditable_id' => $this->auditable_id,
            'auditable_label' => $this->auditable_label,
            'old_values' => $this->old_values,
            'new_values' => $this->new_values,
            'changed_fields' => $this->changed_fields,
            'ip' => $this->ip,
            'user_agent' => $this->user_agent,
            'url' => $this->url,
            'method' => $this->method,
            'request_id' => $this->request_id,
            'prev_hash' => $this->prev_hash,
            'hash' => $this->hash,
            'created_at' => $this->created_at ? \Carbon\Carbon::parse($this->created_at, 'UTC')->format('Y-m-d\TH:i:s.u\Z') : null,
        ];
    }
}
