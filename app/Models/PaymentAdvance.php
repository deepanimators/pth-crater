<?php

namespace Crater\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * The part of a customer payment that is not applied to an invoice (no invoice chosen, or the amount
 * exceeded what the invoice still owed). `settled_amount` = applied to invoices + refunded.
 */
class PaymentAdvance extends Model
{
    use BelongsToTenant;
    protected $guarded = ['id'];

    protected $casts = ['amount' => 'integer', 'settled_amount' => 'integer'];

    protected $appends = ['balance'];

    public function getBalanceAttribute()
    {
        return (int) $this->amount - (int) $this->settled_amount;
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function scopeWhereCompany($query)
    {
        $query->where('payment_advances.company_id', request()->header('company'));
    }
}
