<?php

namespace Crater\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class BankTransactionResource extends JsonResource
{
    public function toArray($request)
    {
        $acct = function ($relation) {
            return $this->when($this->relationLoaded($relation) && $this->{$relation}, function () use ($relation) {
                return ['id' => $this->{$relation}->id, 'code' => $this->{$relation}->code, 'name' => $this->{$relation}->name];
            });
        };

        return [
            'id' => $this->id,
            'bank_account_id' => $this->bank_account_id,
            'bank_account' => $this->when($this->relationLoaded('bankAccount') && $this->bankAccount, function () {
                return ['id' => $this->bankAccount->id, 'name' => $this->bankAccount->name];
            }),
            'txn_date' => $this->txn_date ? $this->txn_date->format('Y-m-d') : null,
            'description' => $this->description,
            'amount' => (int) $this->amount,
            'balance' => $this->balance,
            'direction' => $this->amount > 0 ? 'in' : 'out',
            'status' => $this->status,
            'external_id' => $this->external_id,
            'category_account_id' => $this->category_account_id,
            'category_account' => $acct('categoryAccount'),
            'suggested_account_id' => $this->suggested_account_id,
            'suggested_account' => $acct('suggestedAccount'),
            'suggestion_reason' => $this->suggestion_reason,
            'confidence' => $this->confidence,
            'journal_entry_id' => $this->journal_entry_id,
            'matched_type' => $this->matched_type,
            'matched_id' => $this->matched_id,
            'rule_id' => $this->rule_id,
            'created_at' => $this->created_at,
        ];
    }
}
