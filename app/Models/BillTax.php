<?php

namespace Crater\Models;

use Illuminate\Database\Eloquent\Model;

class BillTax extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'amount' => 'integer',
        'percent' => 'float',
        'itc_eligible' => 'boolean',
    ];

    public function taxType()
    {
        return $this->belongsTo(TaxType::class);
    }

    public function bill()
    {
        return $this->belongsTo(Bill::class);
    }
}
