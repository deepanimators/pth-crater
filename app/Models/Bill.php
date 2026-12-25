<?php

namespace Crater\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * A purchase bill received from a vendor. Amounts are minor units; item `total` excludes tax,
 * bill total = sub_total - discount_val + tax (same convention as invoices).
 */
class Bill extends Model implements HasMedia
{
    use BelongsToTenant;
    use InteractsWithMedia;

    public const STATUS_DRAFT = 'DRAFT';
    public const STATUS_RECEIVED = 'RECEIVED';
    public const STATUS_COMPLETED = 'COMPLETED';

    public const PAID_UNPAID = 'UNPAID';
    public const PAID_PARTIAL = 'PARTIALLY_PAID';
    public const PAID_PAID = 'PAID';

    protected $guarded = ['id'];

    protected $casts = [
        'discount' => 'float',
        'discount_val' => 'integer',
        'sub_total' => 'integer',
        'tax' => 'integer',
        'total' => 'integer',
        'due_amount' => 'integer',
        'exchange_rate' => 'float',
    ];

    protected $appends = ['formattedBillDate', 'formattedDueDate', 'overdue'];

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function items()
    {
        return $this->hasMany(BillItem::class);
    }

    /** bill-level taxes (tax_per_item = NO) */
    public function taxes()
    {
        return $this->hasMany(BillTax::class)->whereNull('bill_item_id');
    }

    /** every tax row of the bill including per-item ones */
    public function allTaxes()
    {
        return $this->hasMany(BillTax::class);
    }

    public function payments()
    {
        return $this->hasMany(BillPayment::class);
    }

    public function currency()
    {
        return $this->belongsTo(Currency::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function estimate()
    {
        return $this->belongsTo(VendorEstimate::class, 'vendor_estimate_id');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk(config('media-library.disk_name'));
    }

    public function getOverdueAttribute()
    {
        return $this->status !== self::STATUS_DRAFT
            && (int) $this->due_amount > 0
            && $this->due_date
            && Carbon::parse($this->due_date)->lt(Carbon::today());
    }

    public function getFormattedBillDateAttribute()
    {
        $dateFormat = CompanySetting::getSetting('carbon_date_format', $this->company_id) ?: 'Y-m-d';

        return Carbon::parse($this->bill_date)->format($dateFormat);
    }

    public function getFormattedDueDateAttribute()
    {
        if (! $this->due_date) {
            return null;
        }

        $dateFormat = CompanySetting::getSetting('carbon_date_format', $this->company_id) ?: 'Y-m-d';

        return Carbon::parse($this->due_date)->format($dateFormat);
    }

    public function scopeWhereCompany($query)
    {
        $query->where('bills.company_id', request()->header('company'));
    }

    public function scopeApplyFilters($query, array $filters)
    {
        $filters = collect($filters);

        if ($filters->get('search')) {
            $term = '%'.$filters->get('search').'%';
            $query->where(function ($q) use ($term) {
                $q->where('bills.bill_number', like_op(), $term)
                    ->orWhere('bills.vendor_bill_number', like_op(), $term)
                    ->orWhereHas('vendor', function ($v) use ($term) {
                        $v->where('name', like_op(), $term)->orWhere('company_name', like_op(), $term);
                    });
            });
        }

        if ($status = $filters->get('status')) {
            if (in_array($status, [self::PAID_UNPAID, self::PAID_PARTIAL, self::PAID_PAID], true)) {
                $query->where('bills.paid_status', $status);
            } elseif ($status === 'OVERDUE') {
                $query->where('bills.status', '<>', self::STATUS_DRAFT)
                    ->where('bills.due_amount', '>', 0)
                    ->whereDate('bills.due_date', '<', Carbon::today()->toDateString());
            } elseif ($status === 'DUE') {
                $query->where('bills.status', '<>', self::STATUS_DRAFT)->where('bills.due_amount', '>', 0);
            } else {
                $query->where('bills.status', $status);
            }
        }

        if ($filters->get('paid_status')) {
            $query->where('bills.paid_status', $filters->get('paid_status'));
        }

        if ($filters->get('bill_number')) {
            $query->where('bills.bill_number', like_op(), '%'.$filters->get('bill_number').'%');
        }

        if ($filters->get('vendor_id')) {
            $query->where('bills.vendor_id', $filters->get('vendor_id'));
        }

        if ($filters->get('from_date') && $filters->get('to_date')) {
            $query->whereBetween('bills.bill_date', [$filters->get('from_date'), $filters->get('to_date')]);
        }

        $allowed = ['bill_date', 'due_date', 'bill_number', 'total', 'due_amount', 'status', 'paid_status', 'sequence_number', 'created_at'];
        $field = in_array($filters->get('orderByField'), $allowed, true) ? $filters->get('orderByField') : 'sequence_number';
        $direction = strtolower((string) $filters->get('orderBy')) === 'asc' ? 'asc' : 'desc';

        $query->orderBy('bills.'.$field, $direction)->orderBy('bills.id', $direction);
    }

    public function scopePaginateData($query, $limit)
    {
        if ($limit == 'all') {
            return $query->get();
        }

        return $query->paginate($limit);
    }
}
