<?php

namespace Crater\Models;

use Illuminate\Database\Eloquent\Model;

/** TDS section master row of one company (rates in basis points, thresholds in minor units). */
class TdsSection extends Model
{
    protected $table = 'tds_sections';

    protected $guarded = ['id'];

    protected $casts = [
        'is_active' => 'boolean',
        'rate_individual_bp' => 'integer',
        'rate_other_bp' => 'integer',
        'rate_no_pan_bp' => 'integer',
        'threshold_single' => 'integer',
        'threshold_annual' => 'integer',
    ];
}
