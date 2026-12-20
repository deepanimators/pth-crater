<?php

namespace Crater\Services\Purchases;

use Carbon\Carbon;
use Crater\Models\Bill;
use Crater\Models\BillPayment;
use Crater\Models\CompanySetting;
use Crater\Models\Vendor;
use Crater\Services\Accounting\PurchasePostingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * All writes of bills and bill payments. Totals are always recomputed server-side; the ledger is
 * (re)posted after the database transaction has committed.
 */
class BillService
{
    /** @var PurchasePostingService */
    protected $posting;

    public function __construct(PurchasePostingService $posting)
    {
        $this->posting = $posting;
    }

    // ------------------------------------------------------------------ bills

    public function create(int $companyId, ?int $userId, array $data): Bill
    {
        $vendor = Vendor::where('company_id', $companyId)->findOrFail($data['vendor_id']);

        $bill = DB::transaction(function () use ($companyId, $userId, $data, $vendor) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');

            $calc = BillCalculator::calculate($companyId, $data);

            if (! empty($data['bill_number'])) {
                $number = (string) $data['bill_number'];
                $sequence = (int) DB::table('bills')->where('company_id', $companyId)->max('sequence_number') + 1;
            } else {
                [$number, $sequence] = PurchaseNumbers::next('bill', $companyId);
            }

            $bill = Bill::create($this->header($companyId, $userId, $vendor, $data, $calc) + [
                'bill_number' => $number,
                'sequence_number' => $sequence,
                'status' => ! empty($data['receive']) || ($data['status'] ?? null) === Bill::STATUS_RECEIVED ? Bill::STATUS_RECEIVED : Bill::STATUS_DRAFT,
                'paid_status' => Bill::PAID_UNPAID,
                'due_amount' => $calc['total'],
                'base_due_amount' => $this->base($calc['total'], $data['exchange_rate'] ?? 1),
                'unique_hash' => bin2hex(random_bytes(16)),
            ]);

            $this->writeLines($bill, $calc);

            return $bill;
        });

        $this->posting->safely('bill', $bill->id, $companyId);

        return $this->fresh($bill);
    }

    public function update(Bill $bill, ?int $userId, array $data): Bill
    {
        $companyId = (int) $bill->company_id;
        $vendor = Vendor::where('company_id', $companyId)->findOrFail($data['vendor_id'] ?? $bill->vendor_id);

        DB::transaction(function () use ($bill, $data, $vendor, $companyId, $userId) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');

            $calc = BillCalculator::calculate($companyId, $data);
            $paid = (int) $bill->payments()->sum('amount');

            if ($calc['total'] < $paid) {
                throw new PurchaseException('The bill total cannot be lower than the amount already paid ('.($paid / 100).').');
            }

            $header = $this->header($companyId, $userId, $vendor, $data + ['exchange_rate' => $bill->exchange_rate], $calc);
            unset($header['creator_id']);

            if (! empty($data['bill_number']) && $data['bill_number'] !== $bill->bill_number) {
                $header['bill_number'] = $data['bill_number'];
            }

            $bill->update($header);

            $bill->allTaxes()->delete();
            $bill->items()->delete();
            $this->writeLines($bill, $calc);
            $this->recompute($bill);

            if (! empty($data['receive']) && $bill->status === Bill::STATUS_DRAFT) {
                $bill->update(['status' => Bill::STATUS_RECEIVED]);
                $this->recompute($bill);
            }
        });

        $this->posting->safely('bill', $bill->id, $companyId);

        return $this->fresh($bill);
    }

    public function receive(Bill $bill): Bill
    {
        if ($bill->status === Bill::STATUS_DRAFT) {
            $bill->update(['status' => Bill::STATUS_RECEIVED]);
            $this->recompute($bill);
            $this->posting->safely('bill', $bill->id, (int) $bill->company_id);
        }

        return $this->fresh($bill);
    }

    public function clone(Bill $bill, ?int $userId): Bill
    {
        $companyId = (int) $bill->company_id;
        $bill->load('items.taxes', 'taxes');

        $data = [
            'vendor_id' => $bill->vendor_id,
            'bill_date' => Carbon::today()->toDateString(),
            'due_date' => Carbon::today()->addDays((int) optional($bill->vendor)->payment_terms_days ?: 30)->toDateString(),
            'tax_per_item' => $bill->tax_per_item,
            'discount_type' => $bill->discount_type,
            'discount' => $bill->discount,
            'notes' => $bill->notes,
            'currency_id' => $bill->currency_id,
            'exchange_rate' => $bill->exchange_rate,
            'taxes' => $bill->taxes->map(function ($t) {
                return ['tax_type_id' => $t->tax_type_id, 'name' => $t->name, 'percent' => $t->percent, 'compound_tax' => $t->compound_tax, 'itc_eligible' => $t->itc_eligible];
            })->all(),
            'items' => $bill->items->map(function ($i) {
                return [
                    'item_id' => $i->item_id, 'expense_category_id' => $i->expense_category_id, 'account_id' => $i->account_id,
                    'name' => $i->name, 'description' => $i->description, 'unit_name' => $i->unit_name,
                    'quantity' => $i->quantity, 'price' => $i->price, 'discount_type' => $i->discount_type, 'discount' => $i->discount,
                    'taxes' => $i->taxes->map(function ($t) {
                        return ['tax_type_id' => $t->tax_type_id, 'name' => $t->name, 'percent' => $t->percent, 'compound_tax' => $t->compound_tax, 'itc_eligible' => $t->itc_eligible];
                    })->all(),
                ];
            })->all(),
        ];

        return $this->create($companyId, $userId, $data);
    }

    public function delete(Bill $bill): void
    {
        $companyId = (int) $bill->company_id;
        $id = $bill->id;
        $paymentIds = $bill->payments()->pluck('id');

        DB::transaction(function () use ($bill) {
            $bill->payments()->delete();
            $bill->delete();
        });

        foreach ($paymentIds as $paymentId) {
            $this->posting->safely('bill_payment', (int) $paymentId, $companyId);
        }
        $this->posting->safely('bill', $id, $companyId);
    }

    /** paid_status / due_amount / status from the payments that exist now */
    public function recompute(Bill $bill): Bill
    {
        $paid = (int) DB::table('bill_payments')->where('bill_id', $bill->id)->sum('amount');
        $due = max(0, (int) $bill->total - $paid);

        $paidStatus = $paid <= 0 ? Bill::PAID_UNPAID : ($due > 0 ? Bill::PAID_PARTIAL : Bill::PAID_PAID);
        $status = $bill->status;

        if ($status !== Bill::STATUS_DRAFT) {
            $status = ($due <= 0 && (int) $bill->total > 0) ? Bill::STATUS_COMPLETED : Bill::STATUS_RECEIVED;
        }

        $bill->forceFill([
            'due_amount' => $due,
            'base_due_amount' => $this->base($due, $bill->exchange_rate),
            'paid_status' => $paidStatus,
            'status' => $status,
        ])->save();

        return $bill;
    }

    // ------------------------------------------------------------------ payments

    public function createPayment(int $companyId, ?int $userId, Bill $bill, array $data): BillPayment
    {
        $payment = DB::transaction(function () use ($companyId, $userId, $bill, $data) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');
            $bill = Bill::lockForUpdate()->findOrFail($bill->id);

            if ($bill->status === Bill::STATUS_DRAFT) {
                throw new PurchaseException('Mark the bill as received before recording a payment.');
            }

            $amount = (int) $data['amount'];
            if ($amount <= 0) {
                throw new PurchaseException('The payment amount must be greater than zero.');
            }
            if ($amount > (int) $bill->due_amount) {
                throw new PurchaseException('The payment is more than the amount due on this bill.');
            }

            [$number, $sequence] = ! empty($data['payment_number'])
                ? [(string) $data['payment_number'], (int) DB::table('bill_payments')->where('company_id', $companyId)->max('sequence_number') + 1]
                : PurchaseNumbers::next('bill_payment', $companyId);

            $payment = BillPayment::create([
                'company_id' => $companyId,
                'bill_id' => $bill->id,
                'vendor_id' => $bill->vendor_id,
                'payment_number' => $number,
                'sequence_number' => $sequence,
                'payment_date' => $data['payment_date'] ?? Carbon::today()->toDateString(),
                'amount' => $amount,
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'account_id' => $this->ownAccountId($companyId, $data['account_id'] ?? null),
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'exchange_rate' => $bill->exchange_rate,
                'base_amount' => $this->base($amount, $bill->exchange_rate),
                'currency_id' => $bill->currency_id,
                'unique_hash' => bin2hex(random_bytes(16)),
                'creator_id' => $userId,
            ]);

            $this->recompute($bill);

            return $payment;
        });

        $this->posting->safely('bill_payment', $payment->id, $companyId);
        $this->posting->safely('bill', $payment->bill_id, $companyId);

        return $payment->load('bill', 'vendor', 'paymentMethod');
    }

    public function updatePayment(BillPayment $payment, array $data): BillPayment
    {
        $companyId = (int) $payment->company_id;

        DB::transaction(function () use ($payment, $data, $companyId) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');
            $bill = Bill::lockForUpdate()->findOrFail($payment->bill_id);

            $amount = array_key_exists('amount', $data) ? (int) $data['amount'] : (int) $payment->amount;
            $others = (int) DB::table('bill_payments')->where('bill_id', $bill->id)->where('id', '<>', $payment->id)->sum('amount');

            if ($amount <= 0) {
                throw new PurchaseException('The payment amount must be greater than zero.');
            }
            if ($others + $amount > (int) $bill->total) {
                throw new PurchaseException('The payment is more than the amount due on this bill.');
            }

            $payment->update([
                'payment_date' => $data['payment_date'] ?? $payment->payment_date,
                'amount' => $amount,
                'base_amount' => $this->base($amount, $bill->exchange_rate),
                'payment_method_id' => array_key_exists('payment_method_id', $data) ? $data['payment_method_id'] : $payment->payment_method_id,
                'account_id' => array_key_exists('account_id', $data) ? $this->ownAccountId($companyId, $data['account_id']) : $payment->account_id,
                'reference' => array_key_exists('reference', $data) ? $data['reference'] : $payment->reference,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $payment->notes,
                'payment_number' => ! empty($data['payment_number']) ? $data['payment_number'] : $payment->payment_number,
            ]);

            $this->recompute($bill);
        });

        $this->posting->safely('bill_payment', $payment->id, $companyId);
        $this->posting->safely('bill', $payment->bill_id, $companyId);

        return $payment->fresh(['bill', 'vendor', 'paymentMethod']);
    }

    public function deletePayment(BillPayment $payment): void
    {
        $companyId = (int) $payment->company_id;
        $paymentId = $payment->id;
        $billId = $payment->bill_id;

        DB::transaction(function () use ($payment, $billId) {
            $bill = Bill::lockForUpdate()->find($billId);
            $payment->delete();

            if ($bill) {
                $this->recompute($bill);
            }
        });

        $this->posting->safely('bill_payment', $paymentId, $companyId);
        $this->posting->safely('bill', $billId, $companyId);
    }

    // ------------------------------------------------------------------ internals

    protected function header(int $companyId, ?int $userId, Vendor $vendor, array $data, array $calc): array
    {
        $companyCurrency = CompanySetting::getSetting('currency', $companyId);
        $currencyId = $data['currency_id'] ?? $vendor->currency_id ?? $companyCurrency;
        $rate = ((string) $currencyId !== (string) $companyCurrency) ? (float) ($data['exchange_rate'] ?? 1) : 1.0;
        $rate = $rate > 0 ? $rate : 1.0;

        $billDate = $data['bill_date'] ?? Carbon::today()->toDateString();
        $dueDate = $data['due_date'] ?? Carbon::parse($billDate)->addDays((int) ($vendor->payment_terms_days ?: 30))->toDateString();

        return [
            'company_id' => $companyId,
            'vendor_id' => $vendor->id,
            'vendor_bill_number' => $data['vendor_bill_number'] ?? null,
            'bill_date' => $billDate,
            'due_date' => $dueDate,
            'tax_per_item' => $calc['tax_per_item'],
            'discount_per_item' => 'NO',
            'discount_type' => $calc['discount_type'],
            'discount' => $calc['discount'],
            'discount_val' => $calc['discount_val'],
            'sub_total' => $calc['sub_total'],
            'tax' => $calc['tax'],
            'total' => $calc['total'],
            'exchange_rate' => $rate,
            'base_discount_val' => $this->base($calc['discount_val'], $rate),
            'base_sub_total' => $this->base($calc['sub_total'], $rate),
            'base_tax' => $this->base($calc['tax'], $rate),
            'base_total' => $this->base($calc['total'], $rate),
            'currency_id' => $currencyId ?: null,
            'notes' => $data['notes'] ?? null,
            'template_name' => $data['template_name'] ?? null,
            'creator_id' => $userId,
        ];
    }

    protected function writeLines(Bill $bill, array $calc): void
    {
        $rate = (float) $bill->exchange_rate;
        $now = now();

        foreach ($calc['items'] as $row) {
            $taxes = $row['taxes'];
            unset($row['taxes']);

            $item = $bill->items()->create($row + [
                'company_id' => $bill->company_id,
                'exchange_rate' => $rate,
                'base_price' => $this->base($row['price'], $rate),
                'base_discount_val' => $this->base($row['discount_val'], $rate),
                'base_tax' => $this->base($row['tax'], $rate),
                'base_total' => $this->base($row['total'], $rate),
            ]);

            foreach ($taxes as $tax) {
                $item->taxes()->create($this->taxRow($bill, $tax, $rate) + ['bill_id' => $bill->id]);
            }
        }

        foreach ($calc['taxes'] as $tax) {
            $bill->allTaxes()->create($this->taxRow($bill, $tax, $rate));
        }
    }

    protected function taxRow(Bill $bill, array $tax, float $rate): array
    {
        return [
            'company_id' => $bill->company_id,
            'tax_type_id' => $tax['tax_type_id'],
            'name' => $tax['name'],
            'percent' => $tax['percent'],
            'compound_tax' => $tax['compound_tax'],
            'amount' => $tax['amount'],
            'itc_eligible' => $tax['itc_eligible'],
            'exchange_rate' => $rate,
            'base_amount' => $this->base($tax['amount'], $rate),
            'currency_id' => $bill->currency_id,
        ];
    }

    protected function ownAccountId(int $companyId, $accountId): ?int
    {
        if (! $accountId) {
            return null;
        }

        $account = \Crater\Models\Account::where('company_id', $companyId)
            ->whereIn('subtype', ['cash', 'bank', 'other_current_asset'])->find($accountId);

        if (! $account) {
            throw new PurchaseException('Choose a cash or bank account of this company to pay from.');
        }

        return $account->id;
    }

    protected function base($amount, $rate): int
    {
        return (int) round((int) $amount * (float) ($rate ?: 1));
    }

    public function fresh(Bill $bill): Bill
    {
        return Bill::with(self::detailRelations())->find($bill->id);
    }

    public static function detailRelations(): array
    {
        return [
            'vendor.billingAddress.country', 'vendor.shippingAddress.country', 'vendor.currency',
            'items.taxes.taxType', 'taxes.taxType', 'payments.paymentMethod', 'currency', 'creator', 'media',
        ];
    }
}
