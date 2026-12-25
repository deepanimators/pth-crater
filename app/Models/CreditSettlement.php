<?php

namespace Crater\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * How a customer credit (credit note, advance payment) or a debit note was used:
 * APPLY (against an open invoice), REFUND (cash/bank back to the customer), RECEIPT (customer pays a debit note).
 */
class CreditSettlement extends Model
{
    use BelongsToTenant;
    public const KIND_APPLY = 'APPLY';
    public const KIND_REFUND = 'REFUND';
    public const KIND_RECEIPT = 'RECEIPT';

    public const SOURCE_CREDIT_NOTE = 'credit_note';
    public const SOURCE_DEBIT_NOTE = 'debit_note';
    public const SOURCE_PAYMENT = 'payment';

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'integer'];

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function paymentMethod()
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function scopeWhereCompany($query)
    {
        $query->where('credit_settlements.company_id', request()->header('company'));
    }
}
