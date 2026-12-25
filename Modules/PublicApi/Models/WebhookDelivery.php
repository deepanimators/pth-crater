<?php

namespace Modules\PublicApi\Models;

use Illuminate\Database\Eloquent\Model;

class WebhookDelivery extends Model
{
    protected $table = 'public_api_webhook_deliveries';

    protected $guarded = [];

    protected $hidden = ['snapshot'];

    protected $casts = ['next_attempt_at' => 'datetime', 'delivered_at' => 'datetime'];

    public function toManagementArray(): array
    {
        return [
            'id' => (int) $this->id,
            'endpoint_id' => (int) $this->endpoint_id,
            'event_id' => $this->event_id,
            'event_type' => $this->event_type,
            'status' => $this->status,
            'attempts' => (int) $this->attempts,
            'next_attempt_at' => optional($this->next_attempt_at)->toIso8601String(),
            'last_status_code' => $this->last_status_code === null ? null : (int) $this->last_status_code,
            'last_error' => $this->last_error,
            'last_duration_ms' => $this->last_duration_ms === null ? null : (int) $this->last_duration_ms,
            'delivered_at' => optional($this->delivered_at)->toIso8601String(),
            'replay_of' => $this->replay_of === null ? null : (int) $this->replay_of,
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
