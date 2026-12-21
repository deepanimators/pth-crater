<?php

namespace Crater\Models;

use Illuminate\Database\Eloquent\Model;

class SalesNoteTax extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['amount' => 'integer', 'percent' => 'float'];
}
