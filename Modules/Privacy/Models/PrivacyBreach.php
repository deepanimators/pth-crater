<?php

namespace Modules\Privacy\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class PrivacyBreach extends Model
{
    use BelongsToTenant;

    public const SEVERITIES = ['low', 'medium', 'high', 'critical'];

    protected $table = 'privacy_breaches';

    protected $guarded = ['id'];

    protected $casts = [
        'occurred_at' => 'datetime',
        'discovered_at' => 'datetime',
        'board_notify_due_at' => 'datetime',
        'board_notified_at' => 'datetime',
        'principals_notified_at' => 'datetime',
        'closed_at' => 'datetime',
        'affected_principals' => 'integer',
    ];
}
