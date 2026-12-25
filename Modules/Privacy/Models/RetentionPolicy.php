<?php

namespace Modules\Privacy\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class RetentionPolicy extends Model
{
    use BelongsToTenant;

    protected $table = 'privacy_retention_policies';

    protected $guarded = ['id'];

    protected $casts = ['enabled' => 'boolean', 'retention_months' => 'integer'];
}
