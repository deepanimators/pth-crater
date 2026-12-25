<?php

namespace Crater\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class CategorizationRule extends Model
{
    use BelongsToTenant;
    protected $guarded = ['id'];

    protected $casts = [
        'is_active' => 'boolean',
        'priority' => 'integer',
        'times_applied' => 'integer',
    ];

    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    public function scopeWhereCompany($query)
    {
        $query->where('categorization_rules.company_id', request()->header('company'));
    }
}
