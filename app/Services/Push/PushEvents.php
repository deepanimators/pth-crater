<?php

namespace Crater\Services\Push;

use Crater\Support\Modules\ModuleGate;
use Illuminate\Support\Facades\DB;

/**
 * The business events that produce a push. Each one checks the module licence of the company first, resolves the recipients inside
 * that company only, and never throws. When push is disabled (PUSH_ENABLED != true) every method returns before touching the database.
 */
class PushEvents
{
    /** A request needs a decision from $approverIds (Approvals module). */
    public static function approvalRequested(int $companyId, int $requestId, array $approverIds, string $summary): void
    {
        self::dispatch('approvals', $companyId, $approverIds, 'mobile.push.approval_requested', ['summary' => $summary], [
            'type' => 'approval.requested', 'approval_request_id' => $requestId,
        ]);
    }

    /** An online payment was recorded against an invoice (Payment links module). */
    public static function invoicePaid(int $companyId, int $invoiceId, int $amountMinor): void
    {
        $invoice = self::invoice($companyId, $invoiceId);
        if (! $invoice) {
            return;
        }
        self::dispatch('payment-links', $companyId, self::invoiceRecipients($companyId, $invoice), 'mobile.push.invoice_paid',
            ['amount' => self::money($amountMinor), 'number' => $invoice->invoice_number],
            ['type' => 'invoice.paid', 'invoice_id' => $invoiceId]);
    }

    /** The gateway reported a failed payment attempt on a payment link of this invoice (Payment links module). */
    public static function paymentFailed(int $companyId, int $invoiceId, int $amountMinor): void
    {
        $invoice = self::invoice($companyId, $invoiceId);
        if (! $invoice) {
            return;
        }
        self::dispatch('payment-links', $companyId, self::invoiceRecipients($companyId, $invoice), 'mobile.push.payment_failed',
            ['amount' => self::money($amountMinor), 'number' => $invoice->invoice_number],
            ['type' => 'payment.failed', 'invoice_id' => $invoiceId]);
    }

    protected static function dispatch(string $module, int $companyId, array $userIds, string $key, array $replace, array $data): void
    {
        try {
            $notifier = app(PushNotifier::class);
            if (! $notifier->enabled() || ! $userIds || ! ModuleGate::allows($module, $companyId)) {
                return;
            }

            $notifier->notifyUsers($companyId, $userIds, trans($key.'.title', $replace), trans($key.'.body', $replace), $data);
        } catch (\Throwable $e) {
            // push must never break the operation that triggered it
        }
    }

    protected static function invoice(int $companyId, int $invoiceId)
    {
        if (! app(PushNotifier::class)->enabled()) {
            return null;
        }

        return DB::table('invoices')->where('company_id', $companyId)->where('id', $invoiceId)->first(['id', 'invoice_number', 'creator_id']);
    }

    /** the person who issued the invoice and the company owner */
    protected static function invoiceRecipients(int $companyId, $invoice): array
    {
        $owner = DB::table('companies')->where('id', $companyId)->value('owner_id');

        return array_values(array_unique(array_filter([(int) $invoice->creator_id, (int) $owner])));
    }

    protected static function money(int $minor): string
    {
        return number_format($minor / 100, 2);
    }
}
