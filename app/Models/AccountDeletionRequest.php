<?php

namespace Crater\Models;

use Illuminate\Database\Eloquent\Model;

class AccountDeletionRequest extends Model
{
    public const PENDING = 'pending';
    public const COMPLETED = 'completed';
    public const CANCELLED = 'cancelled';
    public const BLOCKED = 'blocked';

    protected $table = 'account_deletion_requests';

    protected $guarded = ['id'];

    protected $casts = [
        'requested_at' => 'datetime',
        'scheduled_for' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'requested_at' => optional($this->requested_at)->toIso8601String(),
            'scheduled_for' => optional($this->scheduled_for)->toIso8601String(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'completed_at' => optional($this->completed_at)->toIso8601String(),
        ];
    }
}
