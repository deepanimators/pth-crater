<?php

namespace Crater\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class BankAccount extends Model
{
    use BelongsToTenant;
    protected $guarded = ['id'];

    protected $hidden = ['access_token_encrypted', 'cursor'];

    protected $casts = [
        'is_active' => 'boolean',
        'last_synced_at' => 'datetime',
        'statement_closing_balance' => 'integer',
    ];

    public function ledgerAccount()
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function transactions()
    {
        return $this->hasMany(BankTransaction::class);
    }

    public function scopeWhereCompany($query)
    {
        $query->where('bank_accounts.company_id', request()->header('company'));
    }
}
