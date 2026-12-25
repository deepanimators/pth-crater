<?php

namespace Modules\PaymentLinks\Services;

use Carbon\Carbon;
use Crater\Models\Payment;
use Crater\Models\PaymentMethod;
use Crater\Services\Accounting\PostingQueue;
use Crater\Services\SerialNumberFormatter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Production recorder: goes through Payment::createPayment (the same path as the Payments screen), so the
 * invoice's due amount / paid status, the customer advance for any excess, serial numbers and the ledger
 * posting (Dr bank/undeposited, Cr receivables via PostingService) behave exactly as for a manual payment.
 */
class InvoicePaymentRecorder implements PaymentRecorder
{
    public function record(int $companyId, int $invoiceId, int $amount, string $reference): int
    {
        $invoice = DB::table('invoices')->where('company_id', $companyId)->where('id', $invoiceId)->first();

        if (! $invoice) {
            throw new PaymentLinkException('Invoice not found for this company.', 404);
        }

        $method = PaymentMethod::firstOrCreate(['company_id' => $companyId, 'name' => 'Razorpay']);

        $serial = (new SerialNumberFormatter())
            ->setModel(new Payment())
            ->setCompany($companyId)
            ->setCustomer($invoice->customer_id)
            ->setNextNumbers();

        $rate = (float) ($invoice->exchange_rate ?: 1);
        $payload = [
            'payment_number' => $serial->getNextNumber(),
            'payment_date' => Carbon::now()->format('Y-m-d'),
            'amount' => $amount,
            'invoice_id' => $invoiceId,
            'payment_method_id' => $method->id,
            'customer_id' => $invoice->customer_id,
            'exchange_rate' => $rate,
            'base_amount' => (int) round($amount * $rate),
            'currency_id' => $invoice->currency_id,
            'company_id' => $companyId,
            'creator_id' => $invoice->creator_id,
            'notes' => 'Razorpay payment '.$reference,
        ];

        $request = new GatewayPaymentRequest(['invoice_id' => $invoiceId, 'amount' => $amount]);
        $request->headers->set('company', (string) $companyId);
        $request->payload = $payload;

        $payment = Payment::createPayment($request);

        // post now instead of at the end of the request (webhook responses must not depend on terminate hooks)
        PostingQueue::flush();

        return (int) $payment->id;
    }
}
