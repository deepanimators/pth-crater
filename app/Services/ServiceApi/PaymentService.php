<?php

namespace Crater\Services\ServiceApi;

use Carbon\Carbon;
use Crater\Models\CompanySetting;
use Crater\Models\ExchangeRateLog;
use Crater\Models\Invoice;
use Crater\Models\Payment;
use Crater\Models\PaymentMethod;
use Crater\Services\Accounting\PaymentAdvanceService;
use Illuminate\Support\Facades\DB;
use Vinkla\Hashids\Facades\Hashids;

/**
 * Records a gateway payment against an invoice through the normal Payment model, so due_amount / paid_status update
 * and the payment is queued for ledger posting exactly like a payment typed in the UI (PostingQueue, after response).
 */
class PaymentService
{
    public const METHODS = ['razorpay' => 'Razorpay', 'stripe' => 'Stripe', 'upi' => 'UPI'];

    /**
     * Must run inside DB::transaction() with the company row locked (NumberAllocator::lockCompany).
     *
     * @param  array{amount:int,method:string,gateway_payment_id:string,paid_at:string}  $p
     */
    public function record(Invoice $invoice, array $p, string $ref, int $userId, int $companyId): Payment
    {
        $invoice = Invoice::where('company_id', $companyId)->lockForUpdate()->findOrFail($invoice->id);

        if ($invoice->status === Invoice::STATUS_DRAFT) {
            throw new ServiceApiException(422, 'invoice_not_issued', 'The invoice is still a draft.');
        }

        $amount = (int) $p['amount'];
        if ($amount > (int) $invoice->due_amount) {
            throw new ServiceApiException(422, 'exceeds_due', 'The payment is larger than the amount still due.', [
                'due_amount' => (int) $invoice->due_amount, 'amount' => $amount,
            ]);
        }

        $method = $this->method($companyId, $p['method']);
        $n = NumberAllocator::next(new Payment(), $companyId, (int) $invoice->customer_id, 'payment_number');
        $rate = (float) $invoice->exchange_rate ?: 1.0;
        $paidAt = Carbon::parse($p['paid_at'])->setTimezone('Asia/Kolkata')->toDateString();

        $invoice->subtractInvoicePayment($amount);

        $payment = $this->withoutPdfJob(function () use ($invoice, $companyId, $userId, $n, $amount, $method, $rate, $paidAt, $p, $ref) {
            $payment = Payment::create([
                'payment_number' => $n['number'],
                'payment_date' => $paidAt,
                'notes' => substr($method->name.' '.$p['gateway_payment_id'], 0, 255),
                'amount' => $amount,
                'invoice_id' => $invoice->id,
                'company_id' => $companyId,
                'payment_method_id' => $method->id,
                'creator_id' => $userId,
                'customer_id' => $invoice->customer_id,
                'exchange_rate' => $rate,
                'base_amount' => GstInvoiceCalculator::base($amount, $rate),
                'currency_id' => $invoice->currency_id,
                'external_ref' => $ref,
            ]);

            $payment->unique_hash = Hashids::connection(Payment::class)->encode($payment->id);
            $payment->sequence_number = $n['sequence'];
            $payment->customer_sequence_number = $n['customer_sequence'];
            $payment->save();

            return $payment;
        });

        PaymentAdvanceService::sync($payment, 0);

        if ((string) $payment->currency_id !== (string) CompanySetting::getSetting('currency', $companyId)) {
            ExchangeRateLog::addExchangeRateLog($payment);
        }

        return $payment;
    }

    /** what identifies a payment request (the external_ref ledger compares it): invoice + the gateway facts */
    public static function fingerprint(int $invoiceId, array $p): array
    {
        return [
            'invoice_id' => $invoiceId, 'amount' => (int) $p['amount'], 'method' => strtolower($p['method']),
            'gateway_payment_id' => $p['gateway_payment_id'], 'paid_at' => Carbon::parse($p['paid_at'])->utc()->format('c'),
        ];
    }

    /** POST /invoices/{id}/payments */
    public function create(int $companyId, int $userId, int $invoiceId, string $ref, array $p): Payment
    {
        return DB::transaction(function () use ($companyId, $userId, $invoiceId, $ref, $p) {
            NumberAllocator::lockCompany($companyId);
            $invoice = Invoice::where('company_id', $companyId)->find($invoiceId);
            if (! $invoice) {
                throw new ServiceApiException(404, 'invoice_not_found', 'No such invoice.', ['invoice_id' => $invoiceId]);
            }

            return $this->record($invoice, $p, $ref, $userId, $companyId);
        });
    }

    /** payment method "Razorpay" / "Stripe" / "UPI" of the company, created on demand */
    public function method(int $companyId, string $key): PaymentMethod
    {
        $name = self::METHODS[strtolower($key)] ?? null;
        if (! $name) {
            throw new ServiceApiException(422, 'validation_failed', 'Unknown payment method.', ['method' => ['Allowed: '.implode(', ', array_keys(self::METHODS))]]);
        }

        $method = PaymentMethod::where('company_id', $companyId)->whereRaw('LOWER(name) = ?', [strtolower($name)])->first();

        return $method ?: PaymentMethod::create(['name' => $name, 'company_id' => $companyId, 'type' => PaymentMethod::TYPE_GENERAL]);
    }

    /** Payment::created queues a PDF render; service payments are rendered lazily through the signed link instead.
     *  Scoped to Payment's own created hook (other jobs dispatched meanwhile are untouched). */
    protected function withoutPdfJob(callable $fn)
    {
        $previous = Payment::$skipPdfJob;
        Payment::$skipPdfJob = true;

        try {
            return $fn();
        } finally {
            Payment::$skipPdfJob = $previous;
        }
    }
}
