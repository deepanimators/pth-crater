<?php

namespace Crater\Models;

use Illuminate\Database\Eloquent\Model;

class ModuleLicense extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'limits' => 'array',
        'company_handles' => 'array',
        'payload' => 'array',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'grace_until' => 'datetime',
        'verified_at' => 'datetime',
        'last_checked_at' => 'datetime',
    ];
}
