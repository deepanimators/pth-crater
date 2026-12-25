<?php

namespace Crater\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * Sales credit note (reduces what the customer owes) or debit note (increases it). Amounts are minor
 * units; item `total` excludes tax and note total = sub_total - discount_val + tax (invoice convention).
 */
class SalesNote extends Model
{
    use BelongsToTenant;
    public const TYPE_CREDIT = 'CREDIT';
    public const TYPE_DEBIT = 'DEBIT';

    public const STATUS_ISSUED = 'ISSUED';
    public const STATUS_PARTIAL = 'PARTIALLY_SETTLED';
    public const STATUS_SETTLED = 'SETTLED';

    /** GSTR-1 CDNR reason list (credit note: sales_return ... ; debit note shares the codes) */
    public const REASONS = [
        'sales_return', 'post_sale_discount', 'deficiency_in_services', 'correction_in_invoice',
        'change_in_pos', 'finalization_of_provisional_assessment', 'others',
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'discount' => 'float',
        'exchange_rate' => 'float',
        'pre_gst' => 'boolean',
        'total' => 'integer',
        'sub_total' => 'integer',
        'taxable_value' => 'integer',
        'tax' => 'integer',
        'balance' => 'integer',
        'settled_amount' => 'integer',
        'cgst_amount' => 'integer',
        'sgst_amount' => 'integer',
        'igst_amount' => 'integer',
        'cess_amount' => 'integer',
        'other_tax_amount' => 'integer',
    ];

    protected $appends = ['formattedNoteDate'];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function currency()
    {
        return $this->belongsTo(Currency::class);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function items()
    {
        return $this->hasMany(SalesNoteItem::class);
    }

    public function taxes()
    {
        return $this->hasMany(SalesNoteTax::class);
    }

    public function settlements()
    {
        return $this->hasMany(CreditSettlement::class, 'source_id')->whereIn('source_type', ['credit_note', 'debit_note']);
    }

    public function getSourceTypeAttribute()
    {
        return $this->note_type === self::TYPE_DEBIT ? 'debit_note' : 'credit_note';
    }

    public function getFormattedNoteDateAttribute()
    {
        $dateFormat = CompanySetting::getSetting('carbon_date_format', $this->company_id) ?: 'Y-m-d';

        return Carbon::parse($this->note_date)->format($dateFormat);
    }

    public function scopeWhereCompany($query)
    {
        $query->where('sales_notes.company_id', request()->header('company'));
    }

    public function scopeApplyFilters($query, array $filters)
    {
        $filters = collect($filters);

        if ($filters->get('note_type')) {
            $query->where('sales_notes.note_type', strtoupper($filters->get('note_type')));
        }

        if ($filters->get('search')) {
            $term = '%'.$filters->get('search').'%';
            $query->where(function ($q) use ($term) {
                $q->where('sales_notes.note_number', like_op(), $term)
                    ->orWhere('sales_notes.original_invoice_number', like_op(), $term)
                    ->orWhere('sales_notes.recipient_gstin', like_op(), $term)
                    ->orWhereHas('customer', function ($c) use ($term) {
                        $c->where('name', like_op(), $term);
                    });
            });
        }

        if ($filters->get('customer_id')) {
            $query->where('sales_notes.customer_id', $filters->get('customer_id'));
        }

        if ($filters->get('invoice_id')) {
            $query->where('sales_notes.invoice_id', $filters->get('invoice_id'));
        }

        if ($filters->get('status')) {
            $query->where('sales_notes.status', strtoupper($filters->get('status')));
        }

        if ($filters->get('open')) {
            $query->where('sales_notes.balance', '>', 0);
        }

        if ($filters->get('from_date') && $filters->get('to_date')) {
            $query->whereBetween('sales_notes.note_date', [$filters->get('from_date'), $filters->get('to_date')]);
        }

        $field = in_array($filters->get('orderByField'), ['note_date', 'note_number', 'total', 'balance', 'created_at'], true) ? $filters->get('orderByField') : 'note_date';
        $order = strtolower((string) $filters->get('orderBy')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy('sales_notes.'.$field, $order)->orderBy('sales_notes.id', 'desc');
    }

    public function scopePaginateData($query, $limit)
    {
        return $limit === 'all' ? $query->get() : $query->paginate((int) $limit);
    }
}
