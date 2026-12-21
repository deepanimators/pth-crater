<?php

namespace Crater\Models;

use Illuminate\Database\Eloquent\Model;

class SalesNoteItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['quantity' => 'float', 'price' => 'integer', 'total' => 'integer', 'tax' => 'integer', 'discount_val' => 'integer'];

    public function salesNote()
    {
        return $this->belongsTo(SalesNote::class);
    }

    public function taxes()
    {
        return $this->hasMany(SalesNoteTax::class, 'sales_note_item_id');
    }
}
