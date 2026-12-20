<?php

namespace Crater\Models;

use Illuminate\Database\Eloquent\Model;

class VendorAddress extends Model
{
    protected $guarded = ['id'];

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function country()
    {
        return $this->belongsTo(Country::class);
    }
}
