<?php

namespace Modules\GstCompliance\Ewb;

use Illuminate\Support\Facades\DB;
use Modules\GstCompliance\EInvoice\EInvoiceException;
use Modules\GstCompliance\Gsp\CredentialStore;
use Modules\GstCompliance\Gsp\GspClient;
use Modules\GstCompliance\Gsp\GspException;
use Modules\GstCompliance\Gsp\GspGateway;
use Modules\GstCompliance\Gsp\GspSession;
use Modules\GstCompliance\Outbox\OutboxService;
use Modules\GstCompliance\Support\Audit;

/**
 * E-way bill life cycle in `gst_ewaybills`:  pending -> generated -> (vehicle updates, extension) -> cancelled | expired;  failed on rejection.
 * Reuses the GSP credentials and outbox of the e-invoice flow. Validity: the portal's valid_upto is authoritative; `validity()`
 * derives valid / expiring / expired from it and `expectedValidity()` shows the rule-of-thumb (1 day per 100 km) for the UI.
 */
class EwayBillService
{
    private $builder;
    private $gateway;
    private $outbox;
    private $store;
    /** @var callable|null */
    public $clock;

    public function __construct(EwayBillPayloadBuilder $builder, GspGateway $gateway, OutboxService $outbox, CredentialStore $store)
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

    public function find(int $companyId, int $id): ?object
    {
        return DB::table('gst_ewaybills')->where('company_id', $companyId)->where('id', $id)->first();
    }

    /** @throws EInvoiceException */
    public function request(int $companyId, int $invoiceId, array $transport): object
    {
        $active = DB::table('gst_ewaybills')->where('company_id', $companyId)->where('invoice_id', $invoiceId)
            ->whereIn('status', ['pending', 'generated'])->first();
        if ($active) {
            throw EInvoiceException::one('invoice', 'ewb_exists', 'This invoice already has an active e-way bill ('.($active->ewb_no ?: 'pending').').');
        }

        $b = $this->builder->build($companyId, $invoiceId, $transport);
        if (! $this->store->flags($companyId, $b['gstin'])['ewb']) {
            throw EInvoiceException::one('company', 'ewb_not_enabled', 'E-way bill is not enabled for GSTIN '.$b['gstin'].'.');
        }

        $json = json_encode($b['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $hash = hash('sha256', $json);
        $id = DB::table('gst_ewaybills')->insertGetId([
            'company_id' => $companyId, 'invoice_id' => $invoiceId, 'gstin' => $b['gstin'], 'status' => 'pending', 'payload_hash' => $hash, 'payload' => $json,
            'distance_km' => $b['distance_km'], 'vehicle_no' => $b['vehicle_no'], 'transporter_id' => $b['transporter_id'], 'trans_mode' => $b['trans_mode'],
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $key = 'ewb-gen:'.$id.':'.substr($hash, 0, 24);
        $this->outbox->enqueue($companyId, 'ewb.generate', 'ewb', (int) $id, ['ewb_id' => (int) $id, 'key' => $key], $key);
        Audit::log('created', $companyId, 'GstEwayBill', $id, $b['payload']['docNo'], [], ['status' => 'pending', 'invoice_id' => $invoiceId]);

        return $this->find($companyId, (int) $id);
    }

    public function performGenerate(object $job, array $p): array
    {
        $row = $this->find((int) $job->company_id, $p['ewb_id']);
        if (! $row || $row->status !== 'pending') {
            return ['skipped' => $row->status ?? 'missing'];
        }
        $body = json_decode($row->payload, true);
        $res = $this->gateway->call((int) $row->company_id, $row->gstin, function (GspClient $c, GspSession $s) use ($body, $p) {
            return $c->generateEwb($s, $body, $p['key']);
        });

        $history = [['vehicle_no' => $row->vehicle_no, 'reason' => '4', 'at' => $res['ewb_date']]];
        DB::table('gst_ewaybills')->where('id', $row->id)->update([
            'status' => 'generated', 'ewb_no' => (string) $res['ewb_no'], 'ewb_date' => $res['ewb_date'], 'valid_upto' => $res['valid_upto'],
            'vehicle_history' => $row->vehicle_no ? json_encode($history) : null, 'last_error' => null, 'updated_at' => now(),
        ]);
        Audit::log('status_changed', (int) $row->company_id, 'GstEwayBill', $row->id, (string) $res['ewb_no'], ['status' => 'pending'], ['status' => 'generated', 'ewb_no' => $res['ewb_no']]);

        return ['ewb_no' => (string) $res['ewb_no']];
    }

    public function failGenerate(object $job, array $p, string $message): void
    {
        $row = $this->find((int) $job->company_id, $p['ewb_id']);
        if ($row && $row->status === 'pending') {
            DB::table('gst_ewaybills')->where('id', $row->id)->update(['status' => 'failed', 'last_error' => mb_substr($message, 0, 500), 'updated_at' => now()]);
            Audit::log('status_changed', (int) $row->company_id, 'GstEwayBill', $row->id, null, ['status' => 'pending'], ['status' => 'failed']);
        }
    }

    // ------------------------------------------------------------------ Part B / vehicle

    /** @throws EInvoiceException */
    public function updateVehicle(int $companyId, int $id, string $vehicleNo, string $reasonCode, ?string $remark = null): object
    {
        $row = $this->activeRow($companyId, $id);
        $vehicle = EwayBillPayloadBuilder::normaliseVehicle($vehicleNo);
        if (! EwayBillPayloadBuilder::validVehicle($vehicle)) {
            throw EInvoiceException::one('vehicleNo', 'invalid_vehicle', 'Vehicle number format is invalid (e.g. TN09AB1234).');
        }
        if (! isset(config('gst_compliance.ewb.vehicle_reasons')[$reasonCode])) {
            throw EInvoiceException::one('reason', 'invalid_reason', 'Choose a reason: 1 Breakdown, 2 Transshipment, 3 Others, 4 First time.');
        }
        if ($this->validity($row)['state'] === 'expired') {
            throw EInvoiceException::one('valid_upto', 'ewb_expired', 'The e-way bill has expired; extend it first.');
        }

        $key = 'ewb-veh:'.$row->id.':'.substr(hash('sha256', $vehicle.$reasonCode.count(json_decode($row->vehicle_history ?: '[]', true))), 0, 20);
        $this->outbox->enqueue($companyId, 'ewb.vehicle', 'ewb', (int) $row->id, ['ewb_id' => (int) $row->id, 'vehicle_no' => $vehicle, 'reason' => $reasonCode, 'remark' => (string) $remark], $key);
        Audit::log('updated', $companyId, 'GstEwayBill', $row->id, $row->ewb_no, ['vehicle_no' => $row->vehicle_no], ['vehicle_no' => $vehicle, 'reason' => $reasonCode]);

        return $row;
    }

    public function performVehicle(object $job, array $p): array
    {
        $row = $this->find((int) $job->company_id, $p['ewb_id']);
        if (! $row || $row->status !== 'generated') {
            return ['skipped' => $row->status ?? 'missing'];
        }
        $partB = ['vehicleNo' => $p['vehicle_no'], 'reasonCode' => $p['reason'], 'reasonRem' => $p['remark'], 'transMode' => $row->trans_mode ?: '1'];
        $res = $this->gateway->call((int) $row->company_id, $row->gstin, function (GspClient $c, GspSession $s) use ($row, $partB) {
            return $c->updateEwbVehicle($s, $row->ewb_no, $partB);
        });

        $history = json_decode($row->vehicle_history ?: '[]', true);
        $history[] = ['vehicle_no' => $p['vehicle_no'], 'reason' => $p['reason'], 'at' => $res['updated_at'] ?? date('Y-m-d H:i:s', $this->now())];
        DB::table('gst_ewaybills')->where('id', $row->id)->update(['vehicle_no' => $p['vehicle_no'], 'vehicle_history' => json_encode($history),
            'valid_upto' => $res['valid_upto'] ?? $row->valid_upto, 'last_error' => null, 'updated_at' => now()]);

        return ['ewb_no' => $row->ewb_no, 'vehicle_no' => $p['vehicle_no']];
    }

    public function failNote(object $job, array $p, string $message): void
    {
        $row = $this->find((int) $job->company_id, $p['ewb_id']);
        if ($row && in_array($row->status, ['generated', 'cancel_pending'], true)) {
            $restore = $row->status === 'cancel_pending' ? 'generated' : $row->status;
            DB::table('gst_ewaybills')->where('id', $row->id)->update(['status' => $restore, 'last_error' => mb_substr($message, 0, 500), 'updated_at' => now()]);
        }
    }

    // ------------------------------------------------------------------ extend

    /** Extension is possible from 8 hours before to 8 hours after expiry. @throws EInvoiceException */
    public function extend(int $companyId, int $id, int $remainingDistance, string $reasonCode, ?string $remark = null): object
    {
        $row = $this->activeRow($companyId, $id);
        $window = (int) config('gst_compliance.ewb.expiring_hours', 8) * 3600;
        $valid = strtotime($row->valid_upto);
        if ($this->now() < $valid - $window || $this->now() > $valid + $window) {
            throw EInvoiceException::one('valid_upto', 'extension_window', 'An e-way bill can be extended only within 8 hours before to 8 hours after its expiry.');
        }
        if ($remainingDistance < 1 || $remainingDistance > (int) config('gst_compliance.ewb.max_distance_km')) {
            throw EInvoiceException::one('remainingDistance', 'invalid_distance', 'Remaining distance is required.');
        }
        $key = 'ewb-ext:'.$row->id.':'.substr(hash('sha256', $row->valid_upto), 0, 16);
        $this->outbox->enqueue($companyId, 'ewb.extend', 'ewb', (int) $row->id, ['ewb_id' => (int) $row->id, 'remaining_distance' => $remainingDistance, 'reason' => $reasonCode, 'remark' => (string) $remark], $key);
        Audit::log('updated', $companyId, 'GstEwayBill', $row->id, $row->ewb_no, ['valid_upto' => $row->valid_upto], ['extension_requested' => true]);

        return $row;
    }

    public function performExtend(object $job, array $p): array
    {
        $row = $this->find((int) $job->company_id, $p['ewb_id']);
        if (! $row || $row->status !== 'generated') {
            return ['skipped' => $row->status ?? 'missing'];
        }
        $res = $this->gateway->call((int) $row->company_id, $row->gstin, function (GspClient $c, GspSession $s) use ($row, $p) {
            return $c->extendEwb($s, $row->ewb_no, ['remainingDistance' => $p['remaining_distance'], 'reasonCode' => $p['reason'], 'reasonRem' => $p['remark'], 'vehicleNo' => $row->vehicle_no]);
        });
        DB::table('gst_ewaybills')->where('id', $row->id)->update(['valid_upto' => $res['valid_upto'], 'last_error' => null, 'updated_at' => now()]);

        return ['ewb_no' => $row->ewb_no, 'valid_upto' => $res['valid_upto']];
    }

    // ------------------------------------------------------------------ cancel

    /** @throws EInvoiceException */
    public function cancel(int $companyId, int $id, string $reasonCode, string $remark): object
    {
        $row = $this->activeRow($companyId, $id);
        if (! isset(config('gst_compliance.ewb.cancel_reasons')[$reasonCode])) {
            throw EInvoiceException::one('reason', 'invalid_reason', 'Choose a reason: 1 Duplicate, 2 Order cancelled, 3 Data entry mistake, 4 Others.');
        }
        if (trim($remark) === '' || mb_strlen($remark) > 100) {
            throw EInvoiceException::one('remark', 'invalid_remark', 'A remark of 1 to 100 characters is required.');
        }
        if ($this->now() > strtotime($row->ewb_date) + (int) config('gst_compliance.ewb.cancel_window_hours', 24) * 3600) {
            throw EInvoiceException::one('ewb_date', 'cancel_window_elapsed', 'An e-way bill can be cancelled within 24 hours of generation only.');
        }
        DB::table('gst_ewaybills')->where('id', $row->id)->update(['status' => 'cancel_pending', 'cancel_reason_code' => $reasonCode, 'cancel_remark' => trim($remark), 'updated_at' => now()]);
        $key = 'ewb-cancel:'.$row->id;
        $this->outbox->enqueue($companyId, 'ewb.cancel', 'ewb', (int) $row->id, ['ewb_id' => (int) $row->id], $key);
        Audit::log('status_changed', $companyId, 'GstEwayBill', $row->id, $row->ewb_no, ['status' => 'generated'], ['status' => 'cancel_pending', 'reason' => $reasonCode]);

        return $this->find($companyId, $id);
    }

    public function performCancel(object $job, array $p): array
    {
        $row = $this->find((int) $job->company_id, $p['ewb_id']);
        if (! $row || $row->status !== 'cancel_pending') {
            return ['skipped' => $row->status ?? 'missing'];
        }
        $res = $this->gateway->call((int) $row->company_id, $row->gstin, function (GspClient $c, GspSession $s) use ($row) {
            return $c->cancelEwb($s, $row->ewb_no, $row->cancel_reason_code, $row->cancel_remark);
        });
        DB::table('gst_ewaybills')->where('id', $row->id)->update(['status' => 'cancelled', 'cancelled_at' => $res['cancel_date'] ?? date('Y-m-d H:i:s', $this->now()), 'last_error' => null, 'updated_at' => now()]);
        Audit::log('void', (int) $row->company_id, 'GstEwayBill', $row->id, $row->ewb_no, ['status' => 'cancel_pending'], ['status' => 'cancelled']);

        return ['ewb_no' => $row->ewb_no, 'cancelled' => true];
    }

    // ------------------------------------------------------------------ validity

    /** @return array{state:string,seconds_left:?int} state: none | valid | expiring | expired | cancelled */
    public function validity(object $row, ?int $now = null): array
    {
        $now = $now ?? $this->now();
        if ($row->status === 'cancelled') {
            return ['state' => 'cancelled', 'seconds_left' => null];
        }
        if (! $row->valid_upto || ! in_array($row->status, ['generated', 'cancel_pending', 'expired'], true)) {
            return ['state' => 'none', 'seconds_left' => null];
        }
        $left = strtotime($row->valid_upto) - $now;
        if ($left <= 0) {
            return ['state' => 'expired', 'seconds_left' => $left];
        }

        return ['state' => $left <= (int) config('gst_compliance.ewb.expiring_hours', 8) * 3600 ? 'expiring' : 'valid', 'seconds_left' => $left];
    }

    /** 1 day per 100 km or part thereof (20 km for over-dimensional cargo); minimum 1 day. */
    public static function expectedValidityDays(int $km, bool $overDimensional = false): int
    {
        $per = $overDimensional ? 20 : (int) config('gst_compliance.ewb.km_per_day', 100);

        return max(1, (int) ceil($km / $per));
    }

    /** Scheduler task: mark bills whose validity (plus the 8 h extension grace) has passed. */
    public function sweepExpired(?int $now = null): int
    {
        $now = $now ?? $this->now();
        $cut = date('Y-m-d H:i:s', $now - (int) config('gst_compliance.ewb.expiring_hours', 8) * 3600);

        return (int) DB::table('gst_ewaybills')->where('status', 'generated')->whereNotNull('valid_upto')->where('valid_upto', '<', $cut)
            ->update(['status' => 'expired', 'updated_at' => now()]);
    }

    private function activeRow(int $companyId, int $id): object
    {
        $row = $this->find($companyId, $id);
        if (! $row || $row->status !== 'generated') {
            throw EInvoiceException::one('status', 'not_active', 'Only a generated, active e-way bill can be changed.');
        }

        return $row;
    }
}
