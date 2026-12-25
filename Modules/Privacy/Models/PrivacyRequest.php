<?php

namespace Modules\Privacy\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class PrivacyRequest extends Model
{
    use BelongsToTenant;

    public const TYPES = ['ACCESS', 'CORRECTION', 'ERASURE', 'NOMINEE'];
    public const OPEN = ['received', 'in_progress'];

    protected $table = 'privacy_requests';

    protected $guarded = ['id'];

    protected $casts = [
        'requested_at' => 'datetime',
        'completed_at' => 'datetime',
        'due_at' => 'datetime',
        'extended_until' => 'datetime',
    ];

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** The date the SLA clock runs to: the extension when there is one. */
    public function deadline()
    {
        return $this->extended_until ?: $this->due_at;
    }
}
