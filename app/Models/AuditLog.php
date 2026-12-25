<?php

namespace Crater\Models;

use Crater\Models\Concerns\ImmutableRecords;
use Illuminate\Database\Eloquent\Model;

/**
 * Append-only audit row. Never update or delete rows: the database trigger refuses it.
 * Written only by Crater\Services\Audit\AuditService.
 */
class AuditLog extends Model
{
    use ImmutableRecords;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function violatesImmutability(?array $dirty, array $original): ?string
    {
        return 'audit rows can never be changed or deleted.';
    }

    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
        'user_id' => 'integer',
        'company_id' => 'integer',
    ];

    /** Defence in depth next to the Postgres trigger: audit rows can never be updated or deleted through Eloquent. */
    protected static function booted()
    {
        static::updating(function () {
            throw new \LogicException('audit_logs is append-only');
        });
        static::deleting(function () {
            throw new \LogicException('audit_logs is append-only');
        });
    }

    public function getChangedFieldsAttribute($value)
    {
        return AuditLog::parsePgArray($value);
    }

    public static function parsePgArray($value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if ($value === null || $value === '' || $value === '{}') {
            return [];
        }

        $inner = substr($value, 1, -1);

        return array_map(function ($item) {
            return trim(stripcslashes($item), '"');
        }, str_getcsv($inner));
    }

    public function scopeWhereCompany($query)
    {
        return $query->where('audit_logs.company_id', (int) request()->header('company'));
    }

    public function scopeApplyFilters($query, array $filters)
    {
        $filters = collect($filters);

        if ($filters->get('from_date')) {
            $query->where('audit_logs.created_at', '>=', $filters->get('from_date').' 00:00:00');
        }

        if ($filters->get('to_date')) {
            $query->where('audit_logs.created_at', '<=', $filters->get('to_date').' 23:59:59.999999');
        }

        if ($filters->get('user_id')) {
            $query->where('audit_logs.user_id', $filters->get('user_id'));
        }

        if ($filters->get('event')) {
            $query->where('audit_logs.event', $filters->get('event'));
        }

        if ($filters->get('auditable_type')) {
            $type = $filters->get('auditable_type');
            $query->where(function ($q) use ($type) {
                $q->where('audit_logs.auditable_type', $type)
                    ->orWhere('audit_logs.auditable_type', 'like', '%\\'.$type);
            });
        }

        if ($filters->get('auditable_id')) {
            $query->where('audit_logs.auditable_id', (string) $filters->get('auditable_id'));
        }

        if ($filters->get('search')) {
            $term = '%'.$filters->get('search').'%';
            $query->where(function ($q) use ($term) {
                $q->where('audit_logs.auditable_label', like_op(), $term)
                    ->orWhere('audit_logs.user_name', like_op(), $term)
                    ->orWhere('audit_logs.auditable_type', like_op(), $term);
            });
        }

        return $query;
    }

    public function scopePaginateData($query, $limit)
    {
        if ($limit == 'all') {
            return $query->get();
        }

        return $query->paginate($limit);
    }
}
