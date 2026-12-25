<?php

namespace Crater\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Vendor extends Model
{
    use BelongsToTenant;
    protected $guarded = ['id'];

    protected $casts = [
        'opening_balance' => 'integer',
        'is_active' => 'boolean',
        'payment_terms_days' => 'integer',
    ];

    public function addresses()
    {
        return $this->hasMany(VendorAddress::class);
    }

    public function billingAddress()
    {
        return $this->hasOne(VendorAddress::class)->where('type', 'billing');
    }

    public function shippingAddress()
    {
        return $this->hasOne(VendorAddress::class)->where('type', 'shipping');
    }

    public function bills()
    {
        return $this->hasMany(Bill::class);
    }

    public function payments()
    {
        return $this->hasMany(BillPayment::class);
    }

    public function currency()
    {
        return $this->belongsTo(Currency::class);
    }

    public function scopeWhereCompany($query)
    {
        $query->where('vendors.company_id', request()->header('company'));
    }

    public function scopeApplyFilters($query, array $filters)
    {
        $filters = collect($filters);

        if ($filters->get('search')) {
            $term = '%'.$filters->get('search').'%';
            $query->where(function ($q) use ($term) {
                $q->where('vendors.name', like_op(), $term)
                    ->orWhere('vendors.contact_name', like_op(), $term)
                    ->orWhere('vendors.company_name', like_op(), $term)
                    ->orWhere('vendors.email', like_op(), $term)
                    ->orWhere('vendors.phone', like_op(), $term)
                    ->orWhere('vendors.gstin', like_op(), $term);
            });
        }

        if ($filters->get('display_name')) {
            $query->where('vendors.name', like_op(), '%'.$filters->get('display_name').'%');
        }

        if ($filters->get('contact_name')) {
            $query->where('vendors.contact_name', like_op(), '%'.$filters->get('contact_name').'%');
        }

        if ($filters->get('phone')) {
            $query->where('vendors.phone', like_op(), '%'.$filters->get('phone').'%');
        }

        if ($filters->has('is_active') && $filters->get('is_active') !== '' && $filters->get('is_active') !== null) {
            $query->where('vendors.is_active', filter_var($filters->get('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        $allowed = ['name', 'created_at', 'contact_name', 'phone', 'email', 'due_amount'];
        $field = in_array($filters->get('orderByField'), $allowed, true) ? $filters->get('orderByField') : 'created_at';
        $direction = strtolower((string) $filters->get('orderBy')) === 'asc' ? 'asc' : 'desc';

        $query->orderBy($field === 'due_amount' ? 'due_amount' : 'vendors.'.$field, $direction);
    }

    public function scopePaginateData($query, $limit)
    {
        if ($limit == 'all') {
            return $query->get();
        }

        return $query->paginate($limit);
    }
}
