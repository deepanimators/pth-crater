<?php

namespace Modules\PaymentLinks\Services;

use Crater\Services\Audit\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Modules\PaymentLinks\Gateways\GatewayException;
use Modules\PaymentLinks\Gateways\PaymentGateway;

/**
 * Creating / cancelling payment links for invoices. Every lookup is scoped by company_id: an invoice of
 * another company is "not found" even with a valid id.
 */
class PaymentLinkService
{
    protected $gateway;
    protected $credentials;

    public function __construct(PaymentGateway $gateway, CredentialStore $credentials)
    {
        $this->gateway = $gateway;
        $this->credentials = $credentials;
    }

    public function createForInvoice(int $companyId, int $invoiceId, ?int $userId, ?int $amount = null, int $expiresInDays = 30, bool $acceptPartial = true): array
    {
        $creds = $this->credentials->get($companyId);
        if (! $creds) {
            throw new PaymentLinkException('Razorpay is not configured for this company. Save the key id, key secret and webhook secret first.', 422);
        }

        $invoice = DB::table('invoices')->where('company_id', $companyId)->where('id', $invoiceId)->first();
        if (! $invoice) {
            throw new PaymentLinkException('Invoice not found.', 404);
        }
        if ($invoice->status === 'DRAFT') {
            throw new PaymentLinkException('Send the invoice before collecting payment for it.', 422);
        }

        $due = (int) $invoice->due_amount;
        if ($due <= 0) {
            throw new PaymentLinkException('This invoice has nothing left to pay.', 422);
        }

        $amount = $amount ?? $due;
        if ($amount < 100 || $amount > $due) {
            throw new PaymentLinkException('The amount must be between 1.00 and the amount due ('.number_format($due / 100, 2).').', 422);
        }

        $currency = $this->currency($invoice);
        if ($currency !== 'INR') {
            throw new PaymentLinkException('Razorpay payment links are available for INR invoices only.', 422);
        }

        $customer = $invoice->customer_id ? DB::table('customers')->where('company_id', $companyId)->where('id', $invoice->customer_id)->first() : null;
        $expiresAt = now()->addDays(max(1, min($expiresInDays, 180)));
        $token = Str::random(40);

        try {
            $remote = $this->gateway->createLink($creds, [
                'amount' => $amount,
                'currency' => $currency,
                'reference_id' => 'inv'.$invoiceId.'-'.substr($token, 0, 8),
                'description' => 'Invoice '.$invoice->invoice_number,
                'accept_partial' => $acceptPartial && $amount > 100,
                'customer' => $customer ? ['name' => $customer->name, 'email' => $customer->email, 'contact' => $customer->phone] : [],
                'expire_by' => $expiresAt->getTimestamp(),
                'callback_url' => null,
                'notes' => ['company_id' => (string) $companyId, 'invoice_id' => (string) $invoiceId],
            ]);
        } catch (GatewayException $e) {
            throw new PaymentLinkException($e->getMessage(), 502);
        }

        $id = DB::table('payment_links')->insertGetId([
            'company_id' => $companyId, 'invoice_id' => $invoiceId, 'customer_id' => $invoice->customer_id,
            'provider' => CredentialStore::PROVIDER, 'gateway_link_id' => $remote['id'], 'short_url' => $remote['short_url'],
            'token' => $token, 'amount' => $amount, 'currency' => $currency, 'status' => 'created',
            'expires_at' => $expiresAt, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        AuditService::event('payment_link_created', $companyId, 'PaymentLink', $id, 'Payment link for '.$invoice->invoice_number, null, ['amount' => $amount, 'invoice_id' => $invoiceId]);

        return $this->present((array) DB::table('payment_links')->where('id', $id)->first());
    }

    public function cancel(int $companyId, int $linkId): array
    {
        $link = $this->find($companyId, $linkId);

        if (in_array($link->status, ['paid', 'cancelled', 'expired'], true)) {
            throw new PaymentLinkException('This link is already '.$link->status.'.', 422);
        }

        $creds = $this->credentials->get($companyId);
        if ($creds) {
            try {
                $this->gateway->cancelLink($creds, $link->gateway_link_id);
            } catch (GatewayException $e) {
                throw new PaymentLinkException($e->getMessage(), 502);
            }
        }

        DB::table('payment_links')->where('id', $linkId)->where('company_id', $companyId)->update(['status' => 'cancelled', 'updated_at' => now()]);
        AuditService::event('payment_link_cancelled', $companyId, 'PaymentLink', $linkId, null, ['status' => $link->status], ['status' => 'cancelled']);

        return $this->present((array) $this->find($companyId, $linkId));
    }

    public function find(int $companyId, int $linkId)
    {
        $link = DB::table('payment_links')->where('company_id', $companyId)->where('id', $linkId)->first();
        if (! $link) {
            throw new PaymentLinkException('Payment link not found.', 404);
        }

        return $link;
    }

    public function listForCompany(int $companyId, ?int $invoiceId = null): array
    {
        $q = DB::table('payment_links')->where('company_id', $companyId)->orderByDesc('id')->limit(100);
        if ($invoiceId) {
            $q->where('invoice_id', $invoiceId);
        }

        return $q->get()->map(function ($r) {
            return $this->present((array) $r);
        })->all();
    }

    /** Fresh signed public URL of the pay page (the stored token never leaves the server unsigned). */
    public function signedUrl(string $token, int $days = 30): string
    {
        return URL::temporarySignedRoute('payment-links.pay', now()->addDays($days), ['token' => $token]);
    }

    public function present(array $link): array
    {
        $payments = DB::table('payment_link_payments')->where('company_id', $link['company_id'])->where('payment_link_id', $link['id'])->get(['gateway_payment_id', 'amount', 'refunded_amount', 'status', 'payment_id']);

        return [
            'id' => (int) $link['id'], 'invoice_id' => (int) $link['invoice_id'], 'status' => $link['status'],
            'amount' => (int) $link['amount'], 'amount_paid' => (int) $link['amount_paid'], 'amount_refunded' => (int) $link['amount_refunded'],
            'currency' => $link['currency'], 'expires_at' => $link['expires_at'], 'short_url' => $link['short_url'],
            'pay_url' => $this->signedUrl($link['token']),
            'payments' => $payments->all(),
        ];
    }

    protected function currency($invoice): string
    {
        if (! empty($invoice->currency_id) && Schema::hasTable('currencies') && Schema::hasColumn('currencies', 'code')) {
            $code = DB::table('currencies')->where('id', $invoice->currency_id)->value('code');
            if ($code) {
                return strtoupper($code);
            }
        }

        return 'INR';
    }
}
