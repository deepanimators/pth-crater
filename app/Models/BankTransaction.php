<?php

namespace Crater\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class BankTransaction extends Model
{
    use BelongsToTenant;
    protected $guarded = ['id'];

    protected $casts = [
        'txn_date' => 'date:Y-m-d',
        'amount' => 'integer',
        'balance' => 'integer',
        'confidence' => 'integer',
        'raw' => 'array',
    ];

    public function bankAccount()
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function categoryAccount()
    {
        return $this->belongsTo(Account::class, 'category_account_id');
    }

    public function suggestedAccount()
    {
        return $this->belongsTo(Account::class, 'suggested_account_id');
    }

    public function journalEntry()
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function scopeApplyFilters($query, array $filters)
    {
        $filters = collect($filters);

        if ($filters->get('bank_account_id')) {
            $query->where('bank_transactions.bank_account_id', (int) $filters->get('bank_account_id'));
        }

        if ($filters->get('status')) {
            $query->where('bank_transactions.status', $filters->get('status'));
        }

        if ($filters->get('direction') === 'in') {
            $query->where('bank_transactions.amount', '>', 0);
        } elseif ($filters->get('direction') === 'out') {
            $query->where('bank_transactions.amount', '<', 0);
        }

        if ($filters->get('from_date')) {
            $query->where('bank_transactions.txn_date', '>=', $filters->get('from_date'));
        }

        if ($filters->get('to_date')) {
            $query->where('bank_transactions.txn_date', '<=', $filters->get('to_date'));
        }

        if ($filters->get('search')) {
            $query->where('bank_transactions.description', like_op(), '%'.$filters->get('search').'%');
        }

        $query->orderBy('bank_transactions.txn_date', 'desc')->orderBy('bank_transactions.id', 'desc');
    }

    public function scopePaginateData($query, $limit)
    {
        if ($limit == 'all') {
            return $query->get();
        }

        return $query->paginate($limit);
    }

    public function scopeWhereCompany($query)
    {
        $query->where('bank_transactions.company_id', request()->header('company'));
    }

    /**
     * Stable de-duplication key: date | amount | normalised description | bank account.
     */
    public static function fingerprint($date, int $amount, ?string $description, int $bankAccountId): string
    {
        $normalised = preg_replace('/\s+/', ' ', strtolower(trim((string) $description)));

        return sha1(implode('|', [(string) $date, $amount, $normalised, $bankAccountId]));
    }
}
