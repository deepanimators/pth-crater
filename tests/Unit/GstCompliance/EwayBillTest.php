<?php

namespace Tests\Unit\GstCompliance;

use Illuminate\Support\Facades\DB;
use Modules\GstCompliance\EInvoice\EInvoiceException;
use Modules\GstCompliance\Ewb\EwayBillPayloadBuilder;
use Modules\GstCompliance\Ewb\EwayBillService;
use Modules\GstCompliance\Gsp\GspException;

class EwayBillTest extends GstComplianceTestCase
{
    /** @var EwayBillService */
    private $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedComplianceScenario();
        $this->enableGsp();
        $this->svc = app(EwayBillService::class);
        $this->svc->clock = function () {
            return $this->now;
        };
    }

    private function transport(array $over = []): array
    {
        return array_merge(['trans_mode' => '1', 'distance_km' => 300, 'vehicle_no' => 'TN 09 AB 1234', 'vehicle_type' => 'R'], $over);
    }

    private function codes(callable $fn): array
    {
        try {
            $fn();
        } catch (EInvoiceException $e) {
            return array_column($e->errors, 'code');
        }
        $this->fail('expected EInvoiceException');
    }

    private function generated(int $invoice = 2, array $over = []): object
    {
        $row = $this->svc->request(1, $invoice, $this->transport($over));
        $this->drain();

        return $this->svc->find(1, (int) $row->id);
    }

    public function test_part_a_and_part_b_payload()
    {
        $b = app(EwayBillPayloadBuilder::class)->build(1, 2, $this->transport());
        $p = $b['payload'];

        $this->assertSame(['O', '1', 'INV'], [$p['supplyType'], $p['subSupplyType'], $p['docType']]);
        $this->assertSame('INV-000002/12/26', $p['docNo']);
        $this->assertSame('06/12/2026', $p['docDate']);
        $this->assertSame($this->gstin('33', 'AAACT1234F'), $p['fromGstin']);
        $this->assertSame($this->g['inter'], $p['toGstin']);
        $this->assertSame([600002, 33, 400020, 27], [$p['fromPincode'], $p['fromStateCode'], $p['toPincode'], $p['toStateCode']]);
        $this->assertSame([3000.0, 410.0, 0.0, 0.0, 3410.0], [$p['totalValue'], $p['igstValue'], $p['cgstValue'], $p['sgstValue'], $p['totInvValue']]);

        $this->assertCount(2, $p['itemList']);
        $this->assertSame([8471, 18.0, 0, 0], [$p['itemList'][0]['hsnCode'], $p['itemList'][0]['igstRate'], $p['itemList'][0]['cgstRate'], $p['itemList'][0]['sgstRate']]);

        // Part B
        $this->assertSame(['1', 300, 'TN09AB1234', 'R'], [$p['transMode'], $p['transDistance'], $p['vehicleNo'], $p['vehicleType']]);
        $this->assertSame(['below_threshold'], $b['warnings']);
    }

    public function test_intra_state_goods_use_split_rates_and_unregistered_buyers_are_urp()
    {
        DB::table('invoice_items')->where('invoice_id', 1)->update(['hsn_sac' => '8471']); // make the intra invoice goods
        $p = app(EwayBillPayloadBuilder::class)->build(1, 1, $this->transport())['payload'];
        $this->assertSame([9.0, 9.0, 0], [$p['itemList'][0]['cgstRate'], $p['itemList'][0]['sgstRate'], $p['itemList'][0]['igstRate']]);

        DB::table('addresses')->insert(['customer_id' => 4, 'type' => 'billing', 'address_street_1' => '1 Connaught Place', 'city' => 'New Delhi', 'zip' => '110001']);
        $big = app(EwayBillPayloadBuilder::class)->build(1, 4, $this->transport(['distance_km' => 2200]));
        $this->assertSame('URP', $big['payload']['toGstin']);
        $this->assertSame([], $big['warnings'], 'above the threshold: no warning');
    }

    public function test_services_only_invoice_has_no_goods_to_move()
    {
        $this->assertContains('no_goods', $this->codes(function () {
            app(EwayBillPayloadBuilder::class)->build(1, 1, $this->transport());
        }));
    }

    public function test_transport_validation()
    {
        $codes = $this->codes(function () {
            app(EwayBillPayloadBuilder::class)->build(1, 2, ['trans_mode' => '9', 'distance_km' => 5000, 'vehicle_no' => 'XX']);
        });
        foreach (['invalid_mode', 'invalid_distance', 'invalid_vehicle'] as $c) {
            $this->assertContains($c, $codes);
        }

        $this->assertContains('transport_missing', $this->codes(function () {
            app(EwayBillPayloadBuilder::class)->build(1, 2, ['distance_km' => 10]);
        }));
        $this->assertContains('invalid_transporter', $this->codes(function () {
            app(EwayBillPayloadBuilder::class)->build(1, 2, ['distance_km' => 10, 'transporter_id' => '33AAAAA0000A1Z5']);
        }));

        // transporter id alone is enough at generation (Part B added later)
        $ok = app(EwayBillPayloadBuilder::class)->build(1, 2, ['distance_km' => 10, 'transporter_id' => $this->gstin('29', 'AABCT7777C')]);
        $this->assertSame('', $ok['payload']['vehicleNo']);
    }

    public function test_generation_through_the_outbox_stores_number_validity_and_vehicle()
    {
        $row = $this->svc->request(1, 2, $this->transport());
        $this->assertSame('pending', $row->status);
        $this->assertSame(0, $this->gsp->callsTo('generateEwb'));

        $this->assertSame(1, $this->drain()['done']);
        $row = $this->svc->find(1, (int) $row->id);
        $this->assertSame('generated', $row->status);
        $this->assertMatchesRegularExpression('/^\d{12}$/', $row->ewb_no);
        $this->assertSame('TN09AB1234', $row->vehicle_no);
        $this->assertSame('2026-12-22 23:59:59', $row->valid_upto, '300 km = 3 days from 20 Dec, to midnight');
        $this->assertCount(1, json_decode($row->vehicle_history, true));
    }

    public function test_only_one_active_ewb_per_invoice()
    {
        $this->svc->request(1, 2, $this->transport());
        $this->assertContains('ewb_exists', $this->codes(function () {
            $this->svc->request(1, 2, $this->transport());
        }));
    }

    public function test_ewb_must_be_enabled_for_the_gstin()
    {
        $this->enableGsp(1, null, true, false);
        $this->assertContains('ewb_not_enabled', $this->codes(function () {
            $this->svc->request(1, 2, $this->transport());
        }));
    }

    public function test_validity_tracking_states_and_expiry_sweep()
    {
        $row = $this->generated();
        $this->assertSame('valid', $this->svc->validity($row)['state']);

        $this->now = strtotime('2026-12-22 18:00:00'); // 5 h 59 m left (< 8 h)
        $v = $this->svc->validity($row);
        $this->assertSame('expiring', $v['state']);
        $this->assertSame(21599, $v['seconds_left']);

        $this->now = strtotime('2026-12-23 00:00:01');
        $this->assertSame('expired', $this->svc->validity($row)['state']);

        // swept to "expired" only after the 8 h extension grace has also passed
        $this->assertSame(0, $this->svc->sweepExpired());
        $this->now = strtotime('2026-12-23 08:00:01');
        $this->assertSame(1, $this->svc->sweepExpired());
        $this->assertSame('expired', $this->svc->find(1, (int) $row->id)->status);
        $this->assertSame('expired', $this->svc->validity($this->svc->find(1, (int) $row->id))['state']);
    }

    public function test_expected_validity_rule_of_thumb()
    {
        $this->assertSame(1, EwayBillService::expectedValidityDays(0));
        $this->assertSame(1, EwayBillService::expectedValidityDays(100));
        $this->assertSame(2, EwayBillService::expectedValidityDays(101));
        $this->assertSame(3, EwayBillService::expectedValidityDays(300));
        $this->assertSame(5, EwayBillService::expectedValidityDays(100, true), 'over-dimensional cargo: 20 km per day');
    }

    public function test_vehicle_update_is_validated_queued_and_recorded_in_the_history()
    {
        $row = $this->generated();

        $this->assertContains('invalid_vehicle', $this->codes(function () use ($row) {
            $this->svc->updateVehicle(1, (int) $row->id, 'BAD', '1');
        }));
        $this->assertContains('invalid_reason', $this->codes(function () use ($row) {
            $this->svc->updateVehicle(1, (int) $row->id, 'KA01AB1234', '7');
        }));

        $this->svc->updateVehicle(1, (int) $row->id, 'ka 01 ab 1234', '1', 'Breakdown at Hosur');
        $this->assertSame(1, $this->drain()['done']);

        $row = $this->svc->find(1, (int) $row->id);
        $this->assertSame('KA01AB1234', $row->vehicle_no);
        $history = json_decode($row->vehicle_history, true);
        $this->assertCount(2, $history);
        $this->assertSame(['KA01AB1234', '1'], [$history[1]['vehicle_no'], $history[1]['reason']]);

        // an expired bill must be extended first
        $this->now = strtotime('2026-12-23 01:00:00');
        $this->assertContains('ewb_expired', $this->codes(function () use ($row) {
            $this->svc->updateVehicle(1, (int) $row->id, 'KA01AB9999', '1');
        }));
    }

    public function test_extension_only_inside_the_window()
    {
        $row = $this->generated();
        $this->assertContains('extension_window', $this->codes(function () use ($row) {
            $this->svc->extend(1, (int) $row->id, 150, '1');
        }), 'two days before expiry is too early');

        $this->now = strtotime('2026-12-23 03:00:00'); // 3 h after expiry: allowed
        $this->svc->extend(1, (int) $row->id, 150, '1', 'Transhipment delay');
        $this->assertSame(1, $this->drain()['done']);
        $this->assertSame('2026-12-24 23:59:59', $this->svc->find(1, (int) $row->id)->valid_upto, 'extended by 2 days (150 km)');

        $this->now = strtotime('2027-01-10 00:00:00');
        $this->assertContains('extension_window', $this->codes(function () use ($row) {
            $this->svc->extend(1, (int) $row->id, 150, '1');
        }));
    }

    public function test_cancel_within_24_hours_with_reason_and_remark()
    {
        $row = $this->generated();

        $this->assertContains('invalid_reason', $this->codes(function () use ($row) {
            $this->svc->cancel(1, (int) $row->id, '0', 'x');
        }));
        $this->assertContains('invalid_remark', $this->codes(function () use ($row) {
            $this->svc->cancel(1, (int) $row->id, '2', '   ');
        }));

        $this->now += 3600;
        $this->svc->cancel(1, (int) $row->id, '2', 'Order cancelled by buyer');
        $this->assertSame('cancel_pending', $this->svc->find(1, (int) $row->id)->status);
        $this->drain();
        $row = $this->svc->find(1, (int) $row->id);
        $this->assertSame('cancelled', $row->status);
        $this->assertSame('cancelled', $this->svc->validity($row)['state']);

        // a new e-way bill is possible for the invoice after cancellation
        $this->assertSame('pending', $this->svc->request(1, 2, $this->transport())->status);
    }

    public function test_cancel_after_24_hours_is_refused()
    {
        $row = $this->generated();
        $this->now += 25 * 3600;
        $this->assertContains('cancel_window_elapsed', $this->codes(function () use ($row) {
            $this->svc->cancel(1, (int) $row->id, '2', 'late');
        }));
        $this->assertSame(0, $this->gsp->callsTo('cancelEwb'));
    }

    public function test_portal_rejection_is_recorded_and_state_restored()
    {
        $row = $this->svc->request(1, 2, $this->transport());
        $this->gsp->script('generateEwb', new GspException('validation', 'Invalid pincode distance', '338'));
        $this->assertSame(1, $this->drain()['dead']);
        $row = $this->svc->find(1, (int) $row->id);
        $this->assertSame('failed', $row->status);
        $this->assertStringContainsString('Invalid pincode', $row->last_error);

        $ok = $this->generated(2, ['vehicle_no' => 'TN09AB1235']);
        $this->svc->cancel(1, (int) $ok->id, '3', 'typo');
        $this->gsp->script('cancelEwb', new GspException('validation', 'Cannot cancel: verified in transit'));
        $this->drain();
        $back = $this->svc->find(1, (int) $ok->id);
        $this->assertSame('generated', $back->status);
        $this->assertStringContainsString('verified in transit', $back->last_error);
    }

    public function test_outage_is_retried_and_does_not_create_two_bills()
    {
        $this->svc->request(1, 2, $this->transport());
        $this->gsp->script('generateEwb', ...array_fill(0, 3, new GspException('transient', 'EWB portal down')));
        $this->assertSame(1, $this->drain()['retry']);
        $this->now += 61;
        $this->assertSame(1, $this->drain()['done']);
        $this->assertSame(1, DB::table('gst_ewaybills')->where('status', 'generated')->count());
    }

    public function test_other_company_cannot_change_or_see_the_bill()
    {
        $row = $this->generated();
        $this->enableGsp(2);

        $this->assertNull($this->svc->find(2, (int) $row->id));
        foreach ([
            function () use ($row) { $this->svc->updateVehicle(2, (int) $row->id, 'KA01AB1234', '1'); },
            function () use ($row) { $this->svc->extend(2, (int) $row->id, 100, '1'); },
            function () use ($row) { $this->svc->cancel(2, (int) $row->id, '1', 'x'); },
        ] as $attempt) {
            $this->assertContains('not_active', $this->codes($attempt));
        }
        $this->assertContains('invoice_not_found', $this->codes(function () {
            $this->svc->request(2, 2, $this->transport());
        }));
    }

    public function test_audit_trail()
    {
        $row = $this->generated();
        $this->svc->updateVehicle(1, (int) $row->id, 'KA01AB1234', '1');
        $this->svc->cancel(1, (int) $row->id, '2', 'x');
        $this->drain();

        $events = array_map(function ($a) {
            return $a['event'].':'.($a['new']['status'] ?? $a['new']['reason'] ?? 'vehicle');
        }, $this->audit);
        $this->assertSame(['created:pending', 'status_changed:generated', 'updated:1', 'status_changed:cancel_pending', 'void:cancelled'], $events);
        $this->assertSame([1], array_values(array_unique(array_column($this->audit, 'companyId'))));
    }
}
