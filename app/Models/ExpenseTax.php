<?php

namespace Crater\Models;

use Illuminate\Database\Eloquent\Model;

/** GST contained in an expense (the expense amount is tax-inclusive). */
class ExpenseTax extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['amount' => 'integer', 'percent' => 'float', 'itc_eligible' => 'boolean'];
}
