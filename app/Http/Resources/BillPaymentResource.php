<?php

namespace Crater\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class BillPaymentResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'bill_id' => $this->bill_id,
            'vendor_id' => $this->vendor_id,
            'payment_number' => $this->payment_number,
            'sequence_number' => $this->sequence_number,
            'payment_date' => $this->payment_date,
            'formatted_payment_date' => $this->formattedPaymentDate,
            'amount' => $this->amount,
            'payment_method_id' => $this->payment_method_id,
            'account_id' => $this->account_id,
            'reference' => $this->reference,
            'notes' => $this->notes,
            'exchange_rate' => $this->exchange_rate,
            'base_amount' => $this->base_amount,
            'currency_id' => $this->currency_id,
            'creator_id' => $this->creator_id,
            'unique_hash' => $this->unique_hash,
            'created_at' => $this->created_at,
            'bill' => $this->when($this->relationLoaded('bill') && $this->bill, function () {
                return [
                    'id' => $this->bill->id,
                    'bill_number' => $this->bill->bill_number,
                    'vendor_bill_number' => $this->bill->vendor_bill_number,
                    'total' => $this->bill->total,
                    'due_amount' => $this->bill->due_amount,
                    'paid_status' => $this->bill->paid_status,
                ];
            }),
            'vendor' => $this->when($this->relationLoaded('vendor') && $this->vendor, function () {
                return ['id' => $this->vendor->id, 'name' => $this->vendor->name, 'email' => $this->vendor->email];
            }),
            'payment_method' => $this->when($this->relationLoaded('paymentMethod') && $this->paymentMethod, function () {
                return new PaymentMethodResource($this->paymentMethod);
            }),
            'currency' => $this->when($this->relationLoaded('currency') && $this->currency, function () {
                return new CurrencyResource($this->currency);
            }),
        ];
    }
}
