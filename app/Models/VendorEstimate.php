<?php

namespace Crater\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/** "Estimates (Received)": a quotation a vendor sent us; can be converted into a bill. */
class VendorEstimate extends Model
{
    use BelongsToTenant;
    public const STATUS_DRAFT = 'DRAFT';
    public const STATUS_RECEIVED = 'RECEIVED';
    public const STATUS_ACCEPTED = 'ACCEPTED';
    public const STATUS_REJECTED = 'REJECTED';
    public const STATUS_CONVERTED = 'CONVERTED';

    protected $guarded = ['id'];

    protected $casts = [
        'discount' => 'float',
        'discount_val' => 'integer',
        'sub_total' => 'integer',
        'tax' => 'integer',
        'total' => 'integer',
    ];

    protected $appends = ['formattedEstimateDate', 'formattedExpiryDate'];

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function items()
    {
        return $this->hasMany(VendorEstimateItem::class);
    }

    public function currency()
    {
        return $this->belongsTo(Currency::class);
    }

    public function bill()
    {
        return $this->belongsTo(Bill::class, 'converted_bill_id');
    }

    public function getFormattedEstimateDateAttribute()
    {
        $dateFormat = CompanySetting::getSetting('carbon_date_format', $this->company_id) ?: 'Y-m-d';

        return Carbon::parse($this->estimate_date)->format($dateFormat);
    }

    public function getFormattedExpiryDateAttribute()
    {
        if (! $this->expiry_date) {
            return null;
        }

        $dateFormat = CompanySetting::getSetting('carbon_date_format', $this->company_id) ?: 'Y-m-d';

        return Carbon::parse($this->expiry_date)->format($dateFormat);
    }

    public function scopeWhereCompany($query)
    {
        $query->where('vendor_estimates.company_id', request()->header('company'));
    }

    public function scopeApplyFilters($query, array $filters)
    {
        $filters = collect($filters);

        if ($filters->get('search')) {
            $term = '%'.$filters->get('search').'%';
            $query->where(function ($q) use ($term) {
                $q->where('vendor_estimates.estimate_number', like_op(), $term)
                    ->orWhere('vendor_estimates.vendor_reference', like_op(), $term)
                    ->orWhereHas('vendor', function ($v) use ($term) {
                        $v->where('name', like_op(), $term);
                    });
            });
        }

        if ($filters->get('status')) {
            $query->where('vendor_estimates.status', $filters->get('status'));
        }

        if ($filters->get('vendor_id')) {
            $query->where('vendor_estimates.vendor_id', $filters->get('vendor_id'));
        }

        if ($filters->get('from_date') && $filters->get('to_date')) {
            $query->whereBetween('vendor_estimates.estimate_date', [$filters->get('from_date'), $filters->get('to_date')]);
        }

        $allowed = ['estimate_date', 'expiry_date', 'estimate_number', 'total', 'status', 'sequence_number', 'created_at'];
        $field = in_array($filters->get('orderByField'), $allowed, true) ? $filters->get('orderByField') : 'sequence_number';
        $direction = strtolower((string) $filters->get('orderBy')) === 'asc' ? 'asc' : 'desc';

        $query->orderBy('vendor_estimates.'.$field, $direction)->orderBy('vendor_estimates.id', $direction);
    }

    public function scopePaginateData($query, $limit)
    {
        if ($limit == 'all') {
            return $query->get();
        }

        return $query->paginate($limit);
    }
}
