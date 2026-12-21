<?php

namespace Crater\Models;

use Illuminate\Database\Eloquent\Model;

class CompanyModule extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'enabled' => 'boolean',
        'enabled_at' => 'datetime',
        'config' => 'array',
    ];
}
