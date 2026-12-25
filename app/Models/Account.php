<?php

namespace Crater\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Account extends Model
{
    use BelongsToTenant;
    public const TYPES = ['asset', 'liability', 'equity', 'income', 'expense'];

    protected $guarded = ['id'];

    protected $casts = [
        'is_system' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function lines()
    {
        return $this->hasMany(JournalLine::class);
    }

    public function scopeWhereCompany($query)
    {
        $query->where('accounts.company_id', request()->header('company'));
    }

    public function scopeWhereType($query, $type)
    {
        return $query->where('accounts.type', $type);
    }

    public function scopeApplyFilters($query, array $filters)
    {
        $filters = collect($filters);

        if ($filters->get('type')) {
            $query->where('accounts.type', $filters->get('type'));
        }

        if ($filters->get('subtype')) {
            $query->where('accounts.subtype', $filters->get('subtype'));
        }

        if ($filters->has('is_active') && $filters->get('is_active') !== '' && $filters->get('is_active') !== null) {
            $query->where('accounts.is_active', filter_var($filters->get('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        if ($filters->get('search')) {
            $term = '%'.$filters->get('search').'%';
            $query->where(function ($q) use ($term) {
                $q->where('accounts.name', like_op(), $term)
                    ->orWhere('accounts.code', like_op(), $term);
            });
        }

        $query->orderBy('accounts.code');
    }

    public function scopePaginateData($query, $limit)
    {
        if ($limit == 'all') {
            return $query->get();
        }

        return $query->paginate($limit);
    }

    /**
     * Normal balance side: assets and expenses increase with debits, the rest with credits.
     */
    public function isDebitNormal(): bool
    {
        return in_array($this->type, ['asset', 'expense'], true);
    }
}
