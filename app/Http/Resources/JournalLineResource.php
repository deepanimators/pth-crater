<?php

namespace Crater\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class JournalLineResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'account_id' => $this->account_id,
            'account' => $this->when($this->relationLoaded('account') && $this->account, function () {
                return ['id' => $this->account->id, 'code' => $this->account->code, 'name' => $this->account->name, 'type' => $this->account->type];
            }),
            'debit' => (int) $this->debit,
            'credit' => (int) $this->credit,
            'memo' => $this->memo,
            'customer_id' => $this->customer_id,
            'line_no' => (int) $this->line_no,
        ];
    }
}
