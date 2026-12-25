<?php

namespace Modules\GstCompliance\EInvoice;

use Illuminate\Support\Facades\DB;
use Modules\GstCompliance\Gsp\CredentialStore;
use Modules\GstCompliance\Gsp\GspClient;
use Modules\GstCompliance\Gsp\GspException;
use Modules\GstCompliance\Gsp\GspGateway;
use Modules\GstCompliance\Gsp\GspSession;
use Modules\GstCompliance\Outbox\OutboxService;
use Modules\GstCompliance\Support\Audit;

/**
 * E-invoice life cycle of an invoice, stored in `gst_einvoices` (one row per invoice):
 *
 *   (none) --request--> pending --IRN--> generated --cancel--> cancel_pending --> cancelled
 *                          |                 ^                       |
 *                          +--> failed (validation / retries exhausted; fix and request again)
 *                                            +---- cancel rejected: back to generated (+ last_error)
 *
 * request() validates synchronously (the user sees every problem at once) and enqueues the IRP call in the outbox; the
 * scheduler (or "run now") performs it with retries/backoff. The IRN, ack number/date, signed invoice and signed QR are stored
 * exactly as returned. An invoice with a generated IRN must not be edited or deleted; enforcing that on the invoice
 * save path is listed as a follow-up in docs/enterprise-platform/16-gst-compliance.md.
 */
class EInvoiceService
{
    private $builder;
    private $gateway;
    private $outbox;
    private $store;
    /** @var callable|null */
    public $clock;

    public function __construct(EInvoicePayloadBuilder $builder, GspGateway $gateway, OutboxService $outbox, CredentialStore $store)
    {
        $this->builder = $builder;
        $this->gateway = $gateway;
        $this->outbox = $outbox;
        $this->store = $store;
    }

    private function now(): int
    {
        return $this->clock ? (int) call_user_func($this->clock) : time();
    }

    public function find(int $companyId, int $invoiceId): ?object
    {
        return DB::table('gst_einvoices')->where('company_id', $companyId)->where('invoice_id', $invoiceId)->first();
    }

    /**
     * Validate and queue generation of the IRN. Idempotent: a generated invoice is returned as is.
     *
     * @throws EInvoiceException
     */
    public function request(int $companyId, int $invoiceId): object
    {
        $existing = $this->find($companyId, $invoiceId);
        if ($existing && in_array($existing->status, ['generated', 'cancel_pending'], true)) {
            return $existing;
        }
        if ($existing && $existing->status === 'cancelled') {
            throw EInvoiceException::one('invoice', 'irn_cancelled', 'The IRN of this invoice was cancelled; the invoice number cannot be reported again. Issue a new invoice.');
        }

        $built = $this->builder->build($companyId, $invoiceId);
        $flags = $this->store->flags($companyId, $built['gstin']);
        if (! $flags['einvoice']) {
            throw EInvoiceException::one('company', 'einvoice_not_enabled', 'E-invoicing is not enabled for GSTIN '.$built['gstin'].' (Settings, GST compliance).');
        }

        $json = json_encode($built['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $hash = hash('sha256', $json);
        $key = 'einv-gen:'.substr(hash('sha256', $companyId.':'.$invoiceId.':'.$hash), 0, 40);

        $data = ['gstin' => $built['gstin'], 'status' => 'pending', 'payload_hash' => $hash, 'payload' => $json, 'last_error' => null, 'updated_at' => now()];
        if ($existing) {
            DB::table('gst_einvoices')->where('id', $existing->id)->update($data);
            $id = $existing->id;
        } else {
            $id = DB::table('gst_einvoices')->insertGetId($data + ['company_id' => $companyId, 'invoice_id' => $invoiceId, 'created_at' => now()]);
        }

        $jobId = $this->outbox->enqueue($companyId, 'einvoice.generate', 'einvoice', (int) $id, ['einvoice_id' => (int) $id, 'key' => $key], $key);
        if ($existing && $existing->status === 'failed') {
            $this->outbox->retry($companyId, $jobId); // same payload fixed upstream (e.g. GSP outage): run it again
        }

        Audit::log('status_changed', $companyId, 'GstEInvoice', $id, $built['invoice_number'], ['status' => $existing->status ?? null], ['status' => 'pending']);

        return DB::table('gst_einvoices')->where('id', $id)->first();
    }

    /** Outbox job: call the IRP. */
    public function performGenerate(object $job, array $payload): array
    {
        $row = DB::table('gst_einvoices')->where('id', $payload['einvoice_id'])->where('company_id', $job->company_id)->first();
        if (! $row) {
            throw new GspException(GspException::PERMANENT, 'E-invoice record disappeared.');
        }
        if ($row->status === 'generated') {
            return ['irn' => $row->irn, 'noop' => true];
        }
        if ($row->status !== 'pending') {
            return ['skipped' => $row->status];
        }

        $body = json_decode($row->payload, true);
        $key = $payload['key'];

        try {
            $res = $this->gateway->call((int) $row->company_id, $row->gstin, function (GspClient $c, GspSession $s) use ($body, $key) {
                return $c->generateIrn($s, $body, $key);
            });
        } catch (GspException $e) {
            if ($e->kind !== GspException::DUPLICATE) {
                throw $e;
            }
            // The IRP already holds this document (earlier attempt succeeded but the answer was lost): recover it.
            $irn = $e->data['irn'] ?? hash('sha256', $row->gstin.$this->financialYear($body['DocDtls']['Dt']).$body['DocDtls']['Typ'].$body['DocDtls']['No']);
            $res = $this->gateway->call((int) $row->company_id, $row->gstin, function (GspClient $c, GspSession $s) use ($irn) {
                return $c->getIrn($s, $irn);
            });
        }

        DB::table('gst_einvoices')->where('id', $row->id)->update([
            'status' => 'generated', 'irn' => $res['irn'], 'ack_no' => (string) $res['ack_no'], 'ack_date' => $res['ack_date'],
            'signed_invoice' => $res['signed_invoice'] ?? null, 'signed_qr' => $res['signed_qr'] ?? null, 'last_error' => null, 'updated_at' => now(),
        ]);
        Audit::log('status_changed', (int) $row->company_id, 'GstEInvoice', $row->id, $body['DocDtls']['No'], ['status' => 'pending'], ['status' => 'generated', 'irn' => $res['irn'], 'ack_no' => $res['ack_no']]);

        return ['irn' => $res['irn'], 'ack_no' => (string) $res['ack_no']];
    }

    public function failGenerate(object $job, array $payload, string $message): void
    {
        $row = DB::table('gst_einvoices')->where('id', $payload['einvoice_id'])->where('company_id', $job->company_id)->first();
        if ($row && $row->status === 'pending') {
            DB::table('gst_einvoices')->where('id', $row->id)->update(['status' => 'failed', 'last_error' => mb_substr($message, 0, 500), 'updated_at' => now()]);
            Audit::log('status_changed', (int) $row->company_id, 'GstEInvoice', $row->id, null, ['status' => 'pending'], ['status' => 'failed']);
        }
    }

    /**
     * Queue cancellation of the IRN. Allowed only for a generated IRN inside the cancellation window.
     *
     * @throws EInvoiceException
     */
    public function cancel(int $companyId, int $invoiceId, string $reasonCode, string $remark): object
    {
        $row = $this->find($companyId, $invoiceId);
        if (! $row || $row->status !== 'generated') {
            throw EInvoiceException::one('status', 'not_cancellable', 'Only an invoice with a generated IRN can be cancelled.');
        }
        if (! isset(config('gst_compliance.einvoice.reasons')[$reasonCode])) {
            throw EInvoiceException::one('reason', 'invalid_reason', 'Choose a cancellation reason: 1 Duplicate, 2 Data entry mistake, 3 Order cancelled, 4 Others.');
        }
        $remark = trim($remark);
        if ($remark === '' || mb_strlen($remark) > 100) {
            throw EInvoiceException::one('remark', 'invalid_remark', 'A cancellation remark of 1 to 100 characters is required.');
        }

        $deadline = strtotime($row->ack_date) + (int) config('gst_compliance.einvoice.cancel_window_hours', 24) * 3600;
        if ($this->now() > $deadline) {
            throw EInvoiceException::one('ack_date', 'cancel_window_elapsed', 'The cancellation window of the IRP has passed; issue a credit note instead.');
        }

        DB::table('gst_einvoices')->where('id', $row->id)->update(['status' => 'cancel_pending', 'cancel_reason_code' => $reasonCode, 'cancel_remark' => $remark, 'updated_at' => now()]);
        $key = 'einv-cancel:'.$row->id.':'.substr(hash('sha256', $row->irn), 0, 12);
        $this->outbox->enqueue($companyId, 'einvoice.cancel', 'einvoice', (int) $row->id, ['einvoice_id' => (int) $row->id], $key);
        Audit::log('status_changed', $companyId, 'GstEInvoice', $row->id, $row->irn, ['status' => 'generated'], ['status' => 'cancel_pending', 'reason' => $reasonCode]);

        return DB::table('gst_einvoices')->where('id', $row->id)->first();
    }

    public function performCancel(object $job, array $payload): array
    {
        $row = DB::table('gst_einvoices')->where('id', $payload['einvoice_id'])->where('company_id', $job->company_id)->first();
        if (! $row || $row->status !== 'cancel_pending') {
            return ['skipped' => $row->status ?? 'missing'];
        }

        $res = $this->gateway->call((int) $row->company_id, $row->gstin, function (GspClient $c, GspSession $s) use ($row) {
            return $c->cancelIrn($s, $row->irn, $row->cancel_reason_code, $row->cancel_remark);
        });

        DB::table('gst_einvoices')->where('id', $row->id)->update(['status' => 'cancelled', 'cancelled_at' => $res['cancel_date'] ?? date('Y-m-d H:i:s', $this->now()), 'last_error' => null, 'updated_at' => now()]);
        Audit::log('void', (int) $row->company_id, 'GstEInvoice', $row->id, $row->irn, ['status' => 'cancel_pending'], ['status' => 'cancelled', 'reason' => $row->cancel_reason_code]);

        return ['irn' => $row->irn, 'cancelled' => true];
    }

    public function failCancel(object $job, array $payload, string $message): void
    {
        $row = DB::table('gst_einvoices')->where('id', $payload['einvoice_id'])->where('company_id', $job->company_id)->first();
        if ($row && $row->status === 'cancel_pending') {
            DB::table('gst_einvoices')->where('id', $row->id)->update(['status' => 'generated', 'last_error' => mb_substr('Cancel rejected: '.$message, 0, 500), 'updated_at' => now()]);
            Audit::log('status_changed', (int) $row->company_id, 'GstEInvoice', $row->id, $row->irn, ['status' => 'cancel_pending'], ['status' => 'generated', 'note' => 'cancel_rejected']);
        }
    }

    private function financialYear(string $ddmmyyyy): string
    {
        [, $m, $y] = array_map('intval', explode('/', $ddmmyyyy));
        $start = $m >= 4 ? $y : $y - 1;

        return $start.'-'.substr((string) ($start + 1), 2);
    }
}
