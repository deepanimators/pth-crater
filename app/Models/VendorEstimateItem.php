<?php

namespace Crater\Models;

use Illuminate\Database\Eloquent\Model;

class VendorEstimateItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'price' => 'integer',
        'tax' => 'integer',
        'total' => 'integer',
        'quantity' => 'float',
        'taxes' => 'array',
    ];

    public function estimate()
    {
        return $this->belongsTo(VendorEstimate::class, 'vendor_estimate_id');
    }
}
