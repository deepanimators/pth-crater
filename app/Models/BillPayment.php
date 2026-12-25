<?php

namespace Crater\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class BillPayment extends Model
{
    use BelongsToTenant;
    protected $guarded = ['id'];

    protected $casts = [
        'amount' => 'integer',
    ];

    protected $appends = ['formattedPaymentDate'];

    public function bill()
    {
        return $this->belongsTo(Bill::class);
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function paymentMethod()
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function currency()
    {
        return $this->belongsTo(Currency::class);
    }

    public function getFormattedPaymentDateAttribute()
    {
        $dateFormat = CompanySetting::getSetting('carbon_date_format', $this->company_id) ?: 'Y-m-d';

        return Carbon::parse($this->payment_date)->format($dateFormat);
    }

    public function scopeWhereCompany($query)
    {
        $query->where('bill_payments.company_id', request()->header('company'));
    }

    public function scopeApplyFilters($query, array $filters)
    {
        $filters = collect($filters);

        if ($filters->get('search')) {
            $term = '%'.$filters->get('search').'%';
            $query->where(function ($q) use ($term) {
                $q->where('bill_payments.payment_number', like_op(), $term)
                    ->orWhere('bill_payments.reference', like_op(), $term)
                    ->orWhereHas('vendor', function ($v) use ($term) {
                        $v->where('name', like_op(), $term);
                    })
                    ->orWhereHas('bill', function ($b) use ($term) {
                        $b->where('bill_number', like_op(), $term)->orWhere('vendor_bill_number', like_op(), $term);
                    });
            });
        }

        if ($filters->get('vendor_id')) {
            $query->where('bill_payments.vendor_id', $filters->get('vendor_id'));
        }

        if ($filters->get('bill_id')) {
            $query->where('bill_payments.bill_id', $filters->get('bill_id'));
        }

        if ($filters->get('payment_method_id')) {
            $query->where('bill_payments.payment_method_id', $filters->get('payment_method_id'));
        }

        if ($filters->get('from_date') && $filters->get('to_date')) {
            $query->whereBetween('bill_payments.payment_date', [$filters->get('from_date'), $filters->get('to_date')]);
        }

        $allowed = ['payment_date', 'payment_number', 'amount', 'created_at', 'sequence_number'];
        $field = in_array($filters->get('orderByField'), $allowed, true) ? $filters->get('orderByField') : 'sequence_number';
        $direction = strtolower((string) $filters->get('orderBy')) === 'asc' ? 'asc' : 'desc';

        $query->orderBy('bill_payments.'.$field, $direction)->orderBy('bill_payments.id', $direction);
    }

    public function scopePaginateData($query, $limit)
    {
        if ($limit == 'all') {
            return $query->get();
        }

        return $query->paginate($limit);
    }
}
