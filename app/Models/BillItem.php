<?php

namespace Crater\Models;

use Illuminate\Database\Eloquent\Model;

class BillItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'price' => 'integer',
        'discount_val' => 'integer',
        'tax' => 'integer',
        'total' => 'integer',
        'quantity' => 'float',
        'discount' => 'float',
    ];

    public function bill()
    {
        return $this->belongsTo(Bill::class);
    }

    public function taxes()
    {
        return $this->hasMany(BillTax::class);
    }

    public function expenseCategory()
    {
        return $this->belongsTo(ExpenseCategory::class);
    }
}
