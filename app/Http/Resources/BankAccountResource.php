<?php

namespace Crater\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class BankAccountResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'account_id' => $this->account_id,
            'name' => $this->name,
            'institution' => $this->institution,
            'last4' => $this->last4,
            'mask' => $this->last4 ? '**** '.$this->last4 : null,
            'currency_id' => $this->currency_id,
            'provider' => $this->provider,
            'is_active' => (bool) $this->is_active,
            'last_synced_at' => $this->last_synced_at,
            'statement_closing_balance' => $this->statement_closing_balance,
            'statement_closing_date' => $this->statement_closing_date ? substr((string) $this->statement_closing_date, 0, 10) : null,
            'ledger_account' => $this->when($this->relationLoaded('ledgerAccount') && $this->ledgerAccount, function () {
                return ['id' => $this->ledgerAccount->id, 'code' => $this->ledgerAccount->code, 'name' => $this->ledgerAccount->name];
            }),
            'balance' => $this->when(isset($this->resource->balance), function () {
                return (int) $this->resource->balance;
            }),
            'uncategorized_count' => $this->when(isset($this->resource->uncategorized_count), function () {
                return (int) $this->resource->uncategorized_count;
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
