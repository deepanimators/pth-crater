<?php

namespace Crater\Models;

use Illuminate\Database\Eloquent\Model;

class BankTransaction extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'txn_date' => 'date:Y-m-d',
        'amount' => 'integer',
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

    public function journalEntry()
    {
        return $this->belongsTo(JournalEntry::class);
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
