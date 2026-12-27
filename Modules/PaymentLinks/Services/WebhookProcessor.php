<?php

namespace Modules\PaymentLinks\Services;

use Crater\Services\Accounting\LedgerService;
use Crater\Services\Accounting\PostingService;
use Crater\Services\Audit\AuditService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Applies a VERIFIED provider event to the company that owns the webhook key. Exactly-once:
 *  - webhook_inbox (provider, event_id) unique: a redelivered event is acknowledged without processing
 *    (an event whose earlier attempt failed is processed again);
 *  - payment_link_payments (company_id, gateway_payment_id) unique, inserted BEFORE the payment is recorded
 *    and in the same transaction: two concurrent deliveries can never create two payments.
 * A refund also posts a ledger entry (Dr 1200 AR / Cr the bank the receipt went to) per gateway payment: the entry holds the
 * cumulative refunded amount and is re-posted through LedgerService::replaceForSource (reversal + new entry), so it can be
 * reversed again with syncRefundLedger() when the refund is withdrawn.
 */
class WebhookProcessor
{
    public const INBOX_PROVIDER = 'payment_links';

    protected $recorder;

    /** @var array<int,array{0:string,1:int,2:int,3:int}> pushes to send once the transaction committed: [kind, company, invoice, amount] */
    protected $pendingPush = [];

    public function __construct(PaymentRecorder $recorder)
    {
        $this->recorder = $recorder;
    }

    /** @return string processed|ignored|duplicate */
    public function handle(int $companyId, string $eventId, array $event): string
    {
        $inbox = $this->claimInbox($companyId, $eventId, $event);
        if ($inbox === null) {
            return 'duplicate';
        }

        $this->pendingPush = [];

        try {
            $outcome = DB::transaction(function () use ($companyId, $event) {
                return $this->apply($companyId, $event);
            });
        } catch (\Throwable $e) {
            $this->pendingPush = [];
            DB::table('webhook_inbox')->where('id', $inbox)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500), 'updated_at' => now()]);
            throw $e;
        }

        DB::table('webhook_inbox')->where('id', $inbox)->update(['status' => $outcome === 'ignored' ? 'ignored' : 'processed', 'processed_at' => now(), 'updated_at' => now()]);

        $this->flushPush();

        return $outcome;
    }

    /** @return int|null inbox id to process, null if this event was already processed */
    protected function claimInbox(int $companyId, string $eventId, array $event): ?int
    {
        $eventId = $companyId.':'.mb_substr($eventId, 0, 110);

        try {
            return (int) DB::table('webhook_inbox')->insertGetId([
                'provider' => self::INBOX_PROVIDER, 'event_id' => $eventId, 'type' => mb_substr((string) ($event['event'] ?? ''), 0, 80),
                'status' => 'received', 'payload' => json_encode($event), 'received_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (QueryException $e) {
            $row = DB::table('webhook_inbox')->where('provider', self::INBOX_PROVIDER)->where('event_id', $eventId)->first();
            if (! $row) {
                throw $e;
            }

            return $row->status === 'processed' || $row->status === 'ignored' ? null : (int) $row->id;
        }
    }

    protected function apply(int $companyId, array $event): string
    {
        $type = (string) ($event['event'] ?? '');
        $payload = (array) ($event['payload'] ?? []);

        switch ($type) {
            case 'payment_link.paid':
            case 'payment_link.partially_paid':
                return $this->applyPaid($companyId, (array) ($payload['payment_link']['entity'] ?? []), (array) ($payload['payment']['entity'] ?? []));
            case 'payment_link.cancelled':
            case 'payment_link.expired':
                return $this->setLinkStatus($companyId, (array) ($payload['payment_link']['entity'] ?? []), $type === 'payment_link.expired' ? 'expired' : 'cancelled');
            case 'payment.failed':
                return $this->applyFailed($companyId, (array) ($payload['payment_link']['entity'] ?? []), (array) ($payload['payment']['entity'] ?? []));
            case 'refund.processed':
                return $this->applyRefund($companyId, (array) ($payload['refund']['entity'] ?? []));
            default:
                return 'ignored';
        }
    }

    protected function link(int $companyId, array $entity)
    {
        if (empty($entity['id'])) {
            return null;
        }

        return DB::table('payment_links')->where('company_id', $companyId)->where('provider', CredentialStore::PROVIDER)
            ->where('gateway_link_id', (string) $entity['id'])->first();
    }

    protected function applyPaid(int $companyId, array $linkEntity, array $pay): string
    {
        $link = $this->link($companyId, $linkEntity);
        $paymentId = (string) ($pay['id'] ?? '');
        $amount = (int) ($pay['amount'] ?? 0);

        if (! $link || $paymentId === '' || $amount <= 0 || ($pay['status'] ?? 'captured') !== 'captured') {
            return 'ignored';
        }

        // reserve the gateway payment first: a duplicate raises here and rolls the whole transaction back
        try {
            // nested transaction = SAVEPOINT: a unique violation must not abort the outer (Postgres) transaction
            $rowId = DB::transaction(function () use ($companyId, $link, $paymentId, $amount) {
                return DB::table('payment_link_payments')->insertGetId([
                    'company_id' => $companyId, 'payment_link_id' => $link->id, 'gateway_payment_id' => $paymentId, 'amount' => $amount,
                    'status' => 'captured', 'created_at' => now(), 'updated_at' => now(),
                ]);
            });
        } catch (QueryException $e) {
            if (DB::table('payment_link_payments')->where('company_id', $companyId)->where('gateway_payment_id', $paymentId)->exists()) {
                return 'ignored';
            }
            throw $e;
        }

        $tuc = $this->recorder->record($companyId, (int) $link->invoice_id, $amount, $paymentId);
        DB::table('payment_link_payments')->where('id', $rowId)->update(['payment_id' => $tuc]);

        $paid = (int) $link->amount_paid + $amount;
        DB::table('payment_links')->where('id', $link->id)->where('company_id', $companyId)->update([
            'amount_paid' => $paid, 'status' => $paid >= (int) $link->amount ? 'paid' : 'partially_paid', 'updated_at' => now(),
        ]);

        AuditService::event('payment_link_paid', $companyId, 'PaymentLink', $link->id, null, null, ['gateway_payment_id' => $paymentId, 'amount' => $amount, 'payment_id' => $tuc]);
        $this->pendingPush[] = ['paid', $companyId, (int) $link->invoice_id, $amount];

        return 'processed';
    }

    /** A failed attempt does not change the link or the invoice; it only tells the issuer (mobile push) so they can follow up. */
    protected function applyFailed(int $companyId, array $linkEntity, array $pay): string
    {
        $link = $this->link($companyId, $linkEntity);
        if (! $link) {
            return 'ignored';
        }
        $this->pendingPush[] = ['failed', $companyId, (int) $link->invoice_id, (int) ($pay['amount'] ?? $link->amount)];

        return 'processed';
    }

    protected function flushPush(): void
    {
        $pending = $this->pendingPush;
        $this->pendingPush = [];
        foreach ($pending as [$kind, $company, $invoice, $amount]) {
            $kind === 'paid'
                ? \Crater\Services\Push\PushEvents::invoicePaid($company, $invoice, $amount)
                : \Crater\Services\Push\PushEvents::paymentFailed($company, $invoice, $amount);
        }
    }

    protected function setLinkStatus(int $companyId, array $linkEntity, string $status): string
    {
        $link = $this->link($companyId, $linkEntity);
        if (! $link || $link->status === 'paid') {
            return 'ignored';
        }

        DB::table('payment_links')->where('id', $link->id)->where('company_id', $companyId)->update(['status' => $status, 'updated_at' => now()]);

        return 'processed';
    }

    protected function applyRefund(int $companyId, array $refund): string
    {
        $refundId = (string) ($refund['id'] ?? '');
        $amount = (int) ($refund['amount'] ?? 0);
        $row = $refundId !== '' && ! empty($refund['payment_id'])
            ? DB::table('payment_link_payments')->where('company_id', $companyId)->where('gateway_payment_id', (string) $refund['payment_id'])->first()
            : null;

        if (! $row || $amount <= 0) {
            return 'ignored';
        }

        $seen = json_decode($row->refund_ids ?: '[]', true) ?: [];
        if (in_array($refundId, $seen, true)) {
            return 'ignored';
        }
        $seen[] = $refundId;

        $refunded = min((int) $row->amount, (int) $row->refunded_amount + $amount);
        DB::table('payment_link_payments')->where('id', $row->id)->where('company_id', $companyId)->update([
            'refunded_amount' => $refunded, 'status' => $refunded >= (int) $row->amount ? 'refunded' : 'partially_refunded',
            'refund_ids' => json_encode($seen), 'updated_at' => now(),
        ]);

        $this->syncRefundLedger($companyId, (int) $row->id);

        $total = (int) DB::table('payment_link_payments')->where('company_id', $companyId)->where('payment_link_id', $row->payment_link_id)->sum('refunded_amount');
        DB::table('payment_links')->where('id', $row->payment_link_id)->where('company_id', $companyId)->update(['amount_refunded' => $total, 'updated_at' => now()]);

        AuditService::event('payment_link_refunded', $companyId, 'PaymentLink', $row->payment_link_id, null, null, ['refund_id' => $refundId, 'amount' => $amount]);

        return 'processed';
    }

    public const REFUND_SOURCE = 'payment_link_refund';

    /**
     * (Re)post the ledger entry of a gateway payment's refunds from its current refunded_amount; 0 reverses it.
     * Mirrors the receipt's own live entry (swapped), scaled to the refunded share. No receipt entry (books off) = nothing.
     */
    public function syncRefundLedger(int $companyId, int $rowId): void
    {
        $row = DB::table('payment_link_payments')->where('company_id', $companyId)->where('id', $rowId)->first();
        if (! $row || ! app(PostingService::class)->enabled($companyId)) {
            return;
        }

        $ledger = app(LedgerService::class);
        $entry = null;
        $refunded = (int) $row->refunded_amount;
        $receipt = ! empty($row->payment_id) && $refunded > 0 ? $ledger->liveEntries($companyId, 'payment', (int) $row->payment_id)->first() : null;

        if ($receipt) {
            $lines = $receipt->lines()->get();
            $base = (int) $lines->sum('debit');
            $amount = (int) round($base * min($refunded, (int) $row->amount) / max(1, (int) $row->amount));
            if ($amount > 0) {
                $entry = [
                    'date' => now()->toDateString(),
                    'memo' => 'Refund of '.$receipt->number.' ('.$row->gateway_payment_id.')',
                    'lines' => $lines->map(function ($l) use ($amount) {
                        $isDebit = (int) $l->credit > 0;   // swap the receipt: its credit side (AR) is debited back

                        return ['account_id' => $l->account_id, 'debit' => $isDebit ? $amount : 0, 'credit' => $isDebit ? 0 : $amount,
                            'memo' => 'Payment link refund', 'customer_id' => $l->customer_id];
                    })->all(),
                ];
            }
        }

        $ledger->replaceForSource($companyId, self::REFUND_SOURCE, (int) $row->id, $entry);
    }
}
