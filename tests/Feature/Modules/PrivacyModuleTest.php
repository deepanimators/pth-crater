<?php

namespace Tests\Feature\Modules;

use Carbon\Carbon;
use Crater\Models\AuditLog;
use Crater\Models\CompanySetting;
use Crater\Models\Customer;
use Crater\Models\Invoice;
use Crater\Services\Audit\AuditService;
use Crater\Support\Rbac\RoleTemplates;
use Silber\Bouncer\BouncerFacade;
use Illuminate\Support\Facades\DB;
use Modules\Privacy\Models\PrivacyBreach;
use Modules\Privacy\Models\PrivacyRequest;
use Modules\Privacy\Services\Clock;
use Tests\Unit\ModulesExtra\Support\PlatformTestCase;

/**
 * Privacy module (DPDP): consent log, request workflow + SLA clock, breach register + 72 h clock, transfer register, retention,
 * tenant-scoped export, anonymising erasure, audit logging, licence gate and RBAC.
 *
 * sqlite caveat: the audit-trail immutability triggers and advisory lock are Postgres-only (PgShimConnection fakes the lock).
 */
class PrivacyModuleTest extends PlatformTestCase
{
    private const EMAIL = 'jane.principal@example.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->grandfather([1]);
        Carbon::setTestNow();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api(string $method, string $path, array $body = [], $user = null, int $company = 1)
    {
        return $this->apiAs($user ?: $this->userA, $company, $method, '/api/v1/privacy'.$path, $body);
    }

    private function customer(int $company = 1, array $attrs = []): Customer
    {
        return Customer::factory()->create($attrs + ['company_id' => $company, 'name' => 'Jane Principal', 'email' => self::EMAIL, 'phone' => '9999999999']);
    }

    private function audit(string $event)
    {
        AuditService::drain(true);

        return AuditLog::where('event', $event)->get();
    }

    private function openRequest(string $type, ?int $subject, array $extra = []): array
    {
        $res = $this->api('POST', '/requests', ['type' => $type, 'subject_type' => 'customer', 'subject_id' => $subject, 'requester_name' => 'Jane'] + $extra);
        $this->assertSame(201, $res->getStatusCode(), $res->getContent());

        return $res->json('data');
    }

    // ------------------------------------------------------------------ module gate + RBAC

    public function test_licence_gate_and_rbac(): void
    {
        $this->assertSame(200, $this->api('GET', '/overview')->getStatusCode());
        $this->assertSame(402, $this->api('GET', '/overview', [], $this->userB, 2)->getStatusCode(), 'company 2 is not licensed');

        $member = $this->makeMember($this->companyA);
        $this->assertSame(403, $this->api('GET', '/overview', [], $member)->getStatusCode(), 'no role, no access');

        config(['rbac.legacy_fallback' => false]);
        RoleTemplates::seed(1);
        BouncerFacade::scope()->to(1);
        $member->assign('auditor');
        BouncerFacade::refresh();
        $auditor = $member->fresh();

        $this->assertSame(200, $this->api('GET', '/requests', [], $auditor)->getStatusCode());
        $this->assertSame(403, $this->api('POST', '/requests', ['type' => 'ACCESS', 'subject_type' => 'customer', 'subject_id' => 1], $auditor)->getStatusCode(), 'auditor is read-only');
    }

    // ------------------------------------------------------------------ consent log

    public function test_consent_log_is_append_only_and_current_state_is_the_latest_line(): void
    {
        $c = $this->customer();
        $body = ['subject_type' => 'customer', 'subject_id' => $c->id, 'purpose' => 'marketing e-mail', 'notice_version' => 'v2'];

        $this->assertSame(201, $this->api('POST', '/consents', $body + ['action' => 'granted'])->getStatusCode());
        $this->assertSame(201, $this->api('POST', '/consents', $body + ['action' => 'withdrawn'])->getStatusCode());
        $this->api('POST', '/consents', ['purpose' => 'invoicing', 'action' => 'granted', 'subject_type' => 'customer', 'subject_id' => $c->id]);

        $this->assertSame(3, DB::table('privacy_consents')->where('company_id', 1)->count(), 'a withdrawal is a new line, nothing is updated');

        $current = collect($this->api('GET', '/consents/current?subject_type=customer&subject_id='.$c->id)->json('data'))->keyBy('purpose');
        $this->assertSame('withdrawn', $current['marketing e-mail']['action']);
        $this->assertSame('granted', $current['invoicing']['action']);

        $this->assertCount(2, $this->audit('privacy.consent.grant'));
        $this->assertCount(1, $this->audit('privacy.consent.withdraw'));
    }

    public function test_consent_rejects_bad_input_and_foreign_subjects(): void
    {
        $foreign = $this->customer(2);

        $this->assertSame(404, $this->api('POST', '/consents', ['subject_type' => 'customer', 'subject_id' => $foreign->id, 'purpose' => 'p', 'action' => 'granted'])->getStatusCode());
        $this->assertSame(422, $this->api('POST', '/consents', ['subject_type' => 'customer', 'purpose' => 'p', 'action' => 'granted'])->getStatusCode(), 'needs an id or a reference');
        $this->assertSame(422, $this->api('POST', '/consents', ['subject_type' => 'customer', 'subject_ref' => 'a@b.c', 'purpose' => 'p', 'action' => 'maybe'])->getStatusCode());
        $this->assertSame(201, $this->api('POST', '/consents', ['subject_type' => 'other', 'subject_ref' => 'lead@b.c', 'purpose' => 'p', 'action' => 'granted'])->getStatusCode());

        $this->grandfather([1, 2]);
        $this->assertSame([], $this->api('GET', '/consents', [], $this->userB, 2)->json('data'), 'company 2 sees none of company 1');
    }

    // ------------------------------------------------------------------ requests + SLA clock

    public function test_request_gets_reference_and_an_sla_deadline(): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00');
        $c = $this->customer();

        $r = $this->openRequest('ACCESS', $c->id);

        $this->assertSame('DSR-'.str_pad((string) $r['id'], 6, '0', STR_PAD_LEFT), $r['reference']);
        $this->assertSame('received', $r['status']);
        $this->assertSame('2026-12-31', Carbon::parse($r['due_at'])->toDateString(), 'default SLA is 30 days');
        $this->assertSame('on_track', $r['sla']['state']);
        $this->assertCount(1, $this->audit('privacy.request.open'));
    }

    public function test_company_sla_setting_and_overdue_detection(): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00');
        CompanySetting::setSettings(['privacy_request_sla_days' => '10'], 1);
        $c = $this->customer();
        $r = $this->openRequest('ACCESS', $c->id);
        $this->assertSame('2026-12-11', Carbon::parse($r['due_at'])->toDateString());

        Carbon::setTestNow('2026-12-08 10:00:00');
        $this->assertSame('due_soon', $this->api('GET', '/requests/'.$r['id'])->json('data.sla.state'));
        $this->assertSame(0, $this->api('GET', '/overview')->json('data.requests_overdue'));

        Carbon::setTestNow('2026-12-12 10:00:00');
        $this->assertSame('overdue', $this->api('GET', '/requests/'.$r['id'])->json('data.sla.state'));
        $this->assertSame(1, $this->api('GET', '/overview')->json('data.requests_overdue'));
        $this->assertCount(1, $this->api('GET', '/requests?overdue=1')->json('data'));
    }

    public function test_extension_is_allowed_once_with_a_reason_and_within_the_cap(): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00');
        $r = $this->openRequest('ACCESS', $this->customer()->id);

        $this->assertSame(422, $this->api('POST', "/requests/{$r['id']}/extend", ['days' => 99, 'reason' => 'x'])->getStatusCode());
        $this->assertSame(422, $this->api('POST', "/requests/{$r['id']}/extend", ['days' => 5])->getStatusCode(), 'reason required');

        $ok = $this->api('POST', "/requests/{$r['id']}/extend", ['days' => 10, 'reason' => 'identity verification pending']);
        $this->assertSame(200, $ok->getStatusCode());
        $this->assertSame('2027-01-10', Carbon::parse($ok->json('data.extended_until'))->toDateString());

        $this->assertSame(422, $this->api('POST', "/requests/{$r['id']}/extend", ['days' => 5, 'reason' => 'again'])->getStatusCode(), 'once only');
        Carbon::setTestNow('2027-01-05 10:00:00');
        $this->assertSame('due_soon', $this->api('GET', "/requests/{$r['id']}")->json('data.sla.state'), 'the extended deadline (not the original, now past) governs');
    }

    public function test_workflow_states_and_reject_needs_a_reason(): void
    {
        $r = $this->openRequest('ACCESS', $this->customer()->id);

        $this->assertSame('in_progress', $this->api('POST', "/requests/{$r['id']}/start")->json('data.status'));
        $this->assertSame(422, $this->api('POST', "/requests/{$r['id']}/reject", [])->getStatusCode());
        $this->assertSame('rejected', $this->api('POST', "/requests/{$r['id']}/reject", ['reason' => 'identity not verified'])->json('data.status'));
        $this->assertSame(422, $this->api('POST', "/requests/{$r['id']}/start")->getStatusCode(), 'a closed request cannot be reopened');
        $this->assertSame('closed', $this->api('GET', "/requests/{$r['id']}")->json('data.sla.state'));
    }

    public function test_request_validation_and_tenant_isolation(): void
    {
        $foreign = $this->customer(2);
        $own = $this->customer();

        $this->assertSame(422, $this->api('POST', '/requests', ['type' => 'DELETE_EVERYTHING', 'subject_type' => 'customer', 'subject_id' => $own->id])->getStatusCode());
        $this->assertSame(404, $this->api('POST', '/requests', ['type' => 'ACCESS', 'subject_type' => 'customer', 'subject_id' => $foreign->id])->getStatusCode(), 'foreign customer');
        $this->assertSame(422, $this->api('POST', '/requests', ['type' => 'ACCESS', 'subject_type' => 'customer'])->getStatusCode(), 'subject required');

        $r = $this->openRequest('ACCESS', $own->id);
        $this->grandfather([1, 2]);
        $this->assertSame(404, $this->api('GET', '/requests/'.$r['id'], [], $this->userB, 2)->getStatusCode());
        $this->assertSame(404, $this->api('POST', "/requests/{$r['id']}/complete", [], $this->userB, 2)->getStatusCode());
        $this->assertSame([], $this->api('GET', '/requests', [], $this->userB, 2)->json('data'));
        $this->assertSame('received', PrivacyRequest::find($r['id'])->status);
    }

    // ------------------------------------------------------------------ export

    public function test_access_request_exports_only_this_principals_data_without_secrets(): void
    {
        $c = $this->customer(1, ['password' => 'super-secret-hash']);
        $other = $this->customer(1, ['name' => 'Someone Else', 'email' => 'else@example.com']);
        $inv = Invoice::factory()->create(['company_id' => 1, 'customer_id' => $c->id, 'invoice_number' => 'INV-X1']);
        Invoice::factory()->create(['company_id' => 1, 'customer_id' => $other->id, 'invoice_number' => 'INV-OTHER']);

        $r = $this->openRequest('ACCESS', $c->id);
        $done = $this->api('POST', "/requests/{$r['id']}/complete");
        $this->assertSame(200, $done->getStatusCode(), $done->getContent());

        $export = $done->json('export');
        $this->assertSame('customer', $export['subject']['type']);
        $this->assertSame(self::EMAIL, $export['sections']['customer'][0]['email']);
        $this->assertSame(['INV-X1'], array_column($export['sections']['invoices'], 'invoice_number'));

        $blob = json_encode($export);
        $this->assertStringNotContainsString('super-secret-hash', $blob);
        $this->assertStringNotContainsString('INV-OTHER', $blob);
        $this->assertStringNotContainsString('else@example.com', $blob);
        $this->assertArrayNotHasKey('password', $export['sections']['customer'][0]);
        $this->assertSame('completed', $done->json('request.status'));

        // the download route is audit-logged
        $dl = $this->api('GET', "/requests/{$r['id']}/export");
        $this->assertSame(200, $dl->getStatusCode());
        $this->assertCount(1, $this->audit('privacy.export'));
        $this->assertCount(1, $this->audit('privacy.request.done'));
    }

    public function test_direct_export_is_tenant_scoped_and_works_for_vendors(): void
    {
        $this->grandfather([1, 2]);
        $c = $this->customer(1);
        $foreign = $this->customer(2);

        $this->assertSame(200, $this->api('GET', "/principals/customer/{$c->id}/export")->getStatusCode());
        $this->assertSame(404, $this->api('GET', "/principals/customer/{$foreign->id}/export")->getStatusCode(), 'company 1 cannot export company 2 data');
        $this->assertSame(404, $this->api('GET', "/principals/customer/{$c->id}/export", [], $this->userB, 2)->getStatusCode(), 'and vice versa');

        $vid = DB::table('vendors')->insertGetId(['company_id' => 1, 'name' => 'Acme Supplies', 'email' => 'acme@example.com', 'created_at' => now(), 'updated_at' => now()]);
        $res = $this->api('GET', "/principals/vendor/{$vid}/export");
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('acme@example.com', $res->json('sections.vendor.0.email'));
    }

    // ------------------------------------------------------------------ erasure

    public function test_erasure_anonymises_but_keeps_the_books_and_the_audit_trail(): void
    {
        $c = $this->customer();
        $inv = Invoice::factory()->create(['company_id' => 1, 'customer_id' => $c->id, 'invoice_number' => 'INV-KEEP', 'total' => 50000]);
        $r = $this->openRequest('ERASURE', $c->id);

        $plan = $this->api('POST', "/requests/{$r['id']}/complete", []);
        $this->assertSame(422, $plan->getStatusCode(), 'irreversible: needs confirm');
        $this->assertSame(self::EMAIL, Customer::find($c->id)->email, 'nothing changed yet');

        $done = $this->api('POST', "/requests/{$r['id']}/complete", ['confirm' => true, 'reason' => 'withdrawn']);
        $this->assertSame(200, $done->getStatusCode(), $done->getContent());

        $fresh = Customer::find($c->id);
        $this->assertSame('Erased customer #'.$c->id, $fresh->name);
        $this->assertNull($fresh->email);
        $this->assertNull($fresh->phone);
        $this->assertNotNull($fresh->anonymised_at);

        $this->assertSame(50000, (int) Invoice::find($inv->id)->total, 'invoices stay: statutory retention');
        $this->assertSame($c->id, (int) Invoice::find($inv->id)->customer_id);

        $this->assertSame(1, DB::table('privacy_requests')->where('company_id', 1)->where('type', 'ERASURE')->count(), 'one register row, not two');
        $this->assertSame('completed', DB::table('privacy_requests')->where('id', $r['id'])->value('status'));

        $this->assertCount(1, $this->audit('anonymised'));
        $this->assertCount(1, $this->audit('privacy.request.done'));
        // The privacy workflow itself never copies personal values into the trail. (Finding, not fixed here: the generic model observer
        // logged the customer's e-mail/phone in the earlier "created" row, which is append-only and survives anonymisation; see docs/14.)
        // The generic model observer masks e-mail/phone at write time (AuditService::piiToken), so the WHOLE append-only trail,
        // including the earlier "created" row of this customer, holds no raw personal identifier and the chain still verifies.
        AuditService::drain(true);
        $whole = json_encode(AuditLog::where('company_id', 1)->get()->map->toArray()->all());
        $this->assertStringNotContainsString(self::EMAIL, $whole);
        $this->assertStringNotContainsString('9999999999', $whole);
        $this->assertTrue(AuditService::verify(1)['verified']);
        $privacyRows = AuditLog::where('event', 'like', 'privacy.%')->orWhere('event', 'anonymised')->get()->map->toArray()->all();
        $this->assertNotEmpty($privacyRows);
        $this->assertStringNotContainsString(self::EMAIL, json_encode($privacyRows), 'personal values never enter the append-only trail from this module');

        $this->assertSame(422, $this->api('POST', "/requests/{$r['id']}/complete", ['confirm' => true])->getStatusCode(), 'cannot erase twice');
    }

    public function test_vendor_erasure_and_user_erasure_refusal(): void
    {
        $vid = DB::table('vendors')->insertGetId(['company_id' => 1, 'name' => 'Acme Supplies', 'email' => 'acme@example.com', 'gstin' => '33AAAAA0000A1Z5', 'created_at' => now(), 'updated_at' => now()]);
        $res = $this->api('POST', '/requests', ['type' => 'ERASURE', 'subject_type' => 'vendor', 'subject_id' => $vid]);
        $r = $res->json('data');

        $this->assertSame(200, $this->api('POST', "/requests/{$r['id']}/complete", ['confirm' => true])->getStatusCode());
        $v = DB::table('vendors')->find($vid);
        $this->assertSame('Erased vendor #'.$vid, $v->name);
        $this->assertNull($v->email);
        $this->assertSame('33AAAAA0000A1Z5', $v->gstin, 'tax identifier kept for GST record keeping');

        $u = $this->api('POST', '/requests', ['type' => 'ERASURE', 'subject_type' => 'user', 'subject_id' => $this->userA->id])->json('data');
        $this->assertSame(422, $this->api('POST', "/requests/{$u['id']}/complete", ['confirm' => true])->getStatusCode());
        $this->assertNotNull(DB::table('users')->find($this->userA->id)->email);
    }

    // ------------------------------------------------------------------ correction + nominee

    public function test_correction_applies_only_identity_fields(): void
    {
        $c = $this->customer(1, ['gstin' => '33AAAAA0000A1Z5']);
        $r = $this->openRequest('CORRECTION', $c->id);

        $this->assertSame(422, $this->api('POST', "/requests/{$r['id']}/complete", ['corrections' => ['gstin' => '29ZZZZZ9999Z9Z9']])->getStatusCode(), 'tax fields are not correctable here');
        $this->assertSame(422, $this->api('POST', "/requests/{$r['id']}/complete", [])->getStatusCode());

        $done = $this->api('POST', "/requests/{$r['id']}/complete", ['corrections' => ['phone' => '8888888888', 'gstin' => 'IGNORED']]);
        $this->assertSame(200, $done->getStatusCode(), $done->getContent());
        $this->assertSame(['phone'], $done->json('changed_fields'));
        $this->assertSame('8888888888', Customer::find($c->id)->phone);
        $this->assertSame('33AAAAA0000A1Z5', Customer::find($c->id)->gstin);

        $row = $this->audit('privacy.request.done')->first();
        $this->assertSame(['phone'], $row->changed_fields);
        $this->assertStringNotContainsString('8888888888', json_encode($row->toArray()), 'the new value is not copied into the trail');
    }

    public function test_nominee_request_needs_nominee_details_and_a_resolution(): void
    {
        $c = $this->customer();
        $this->assertSame(422, $this->api('POST', '/requests', ['type' => 'NOMINEE', 'subject_type' => 'customer', 'subject_id' => $c->id])->getStatusCode());

        $r = $this->openRequest('NOMINEE', $c->id, ['nominee_name' => 'Ravi', 'nominee_relation' => 'son']);
        $this->assertSame('Ravi', $r['nominee_name']);
        $this->assertSame(422, $this->api('POST', "/requests/{$r['id']}/complete", [])->getStatusCode());
        $this->assertSame('completed', $this->api('POST', "/requests/{$r['id']}/complete", ['resolution' => 'Nomination certificate verified; account closed.'])->json('request.status'));
    }

    // ------------------------------------------------------------------ breach register

    public function test_breach_clock_runs_72_hours_from_discovery(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $res = $this->api('POST', '/breaches', ['title' => 'Lost laptop', 'severity' => 'high', 'affected_principals' => 40]);
        $this->assertSame(201, $res->getStatusCode(), $res->getContent());
        $b = $res->json('data');

        $this->assertSame('BRH-'.str_pad((string) $b['id'], 5, '0', STR_PAD_LEFT), $b['reference']);
        $this->assertSame('2026-12-04 09:00:00', Carbon::parse($b['board_notify_due_at'])->format('Y-m-d H:i:s'));
        $this->assertSame('on_track', $b['clock']['state']);

        Carbon::setTestNow('2026-12-03 23:00:00');
        $this->assertSame('due_soon', $this->api('GET', "/breaches/{$b['id']}")->json('data.clock.state'));

        Carbon::setTestNow('2026-12-04 09:01:00');
        $this->assertSame('overdue', $this->api('GET', "/breaches/{$b['id']}")->json('data.clock.state'));
        $this->assertSame(1, $this->api('GET', '/overview')->json('data.breaches_board_overdue'));

        $this->assertSame('notified', $this->api('POST', "/breaches/{$b['id']}/notify-board")->json('data.clock.state'));
        $this->assertSame(0, $this->api('GET', '/overview')->json('data.breaches_board_overdue'));
        $this->assertSame(422, $this->api('POST', "/breaches/{$b['id']}/notify-board")->getStatusCode(), 'once');
        $this->assertNotNull($this->api('POST', "/breaches/{$b['id']}/notify-principals")->json('data.principals_notified_at'));

        $this->assertCount(1, $this->audit('privacy.breach.report'));
        $this->assertCount(1, $this->audit('privacy.breach.board'));
        $this->assertFalse((bool) $this->audit('privacy.breach.board')->first()->new_values['within_clock'], 'late notification is recorded as such');
    }

    public function test_breach_rules_discovery_time_is_immutable_and_close_needs_notification_and_root_cause(): void
    {
        $b = $this->api('POST', '/breaches', ['title' => 'Phishing', 'discovered_at' => '2026-11-30 08:00:00'])->json('data');
        $this->assertSame('2026-12-03 08:00:00', Carbon::parse($b['board_notify_due_at'])->format('Y-m-d H:i:s'), 'clock starts at discovery, not at registration');

        $this->assertSame(422, $this->api('PUT', "/breaches/{$b['id']}", ['discovered_at' => '2026-12-05 00:00:00'])->getStatusCode(), 'cannot move the clock');
        $this->assertSame(422, $this->api('POST', '/breaches', ['title' => 'x', 'severity' => 'apocalyptic'])->getStatusCode());

        $this->assertSame(422, $this->api('POST', "/breaches/{$b['id']}/close", ['root_cause' => 'weak password'])->getStatusCode(), 'Board first');
        $this->api('POST', "/breaches/{$b['id']}/notify-board");
        $this->assertSame(422, $this->api('POST', "/breaches/{$b['id']}/close", [])->getStatusCode());
        $this->assertSame('closed', $this->api('POST', "/breaches/{$b['id']}/close", ['root_cause' => 'weak password'])->json('data.status'));
        $this->assertSame(422, $this->api('PUT', "/breaches/{$b['id']}", ['title' => 'edit after close'])->getStatusCode());
    }

    public function test_breach_register_is_tenant_scoped(): void
    {
        $this->grandfather([1, 2]);
        $b = $this->api('POST', '/breaches', ['title' => 'A only'])->json('data');

        $this->assertSame(404, $this->api('GET', "/breaches/{$b['id']}", [], $this->userB, 2)->getStatusCode());
        $this->assertSame(404, $this->api('POST', "/breaches/{$b['id']}/notify-board", [], $this->userB, 2)->getStatusCode());
        $this->assertNull(PrivacyBreach::find($b['id'])->board_notified_at);
    }

    // ------------------------------------------------------------------ transfers

    public function test_transfer_register_add_edit_end_never_delete(): void
    {
        $this->grandfather([1, 2]);
        $t = $this->api('POST', '/transfers', ['recipient' => 'Neon Inc', 'country' => 'United States', 'purpose' => 'Database hosting', 'safeguard' => 'DPA + encryption', 'started_on' => '2026-01-01'])->json('data');

        $this->assertSame(200, $this->api('PUT', "/transfers/{$t['id']}", ['notes' => 'AWS us-east-2'])->getStatusCode());
        $this->assertSame(1, count($this->api('GET', '/transfers')->json('data')));
        $this->assertSame(404, $this->api('PUT', "/transfers/{$t['id']}", ['notes' => 'x'], $this->userB, 2)->getStatusCode());
        $this->assertSame([], $this->api('GET', '/transfers', [], $this->userB, 2)->json('data'));
        $this->assertSame(422, $this->api('POST', '/transfers', ['recipient' => 'x'])->getStatusCode());

        $this->assertNotNull($this->api('POST', "/transfers/{$t['id']}/end", ['ended_on' => '2026-12-01'])->json('data.ended_on'));
        $this->assertSame(422, $this->api('POST', "/transfers/{$t['id']}/end")->getStatusCode());
        $this->assertSame(1, DB::table('privacy_transfers')->count(), 'ended, not deleted');
        $this->assertCount(1, $this->audit('privacy.transfer.add'));
        $this->assertCount(1, $this->audit('privacy.transfer.end'));
    }

    // ------------------------------------------------------------------ retention

    public function test_retention_policy_validation_and_read_only_due_report(): void
    {
        $this->assertSame(422, $this->api('PUT', '/retention/audit_logs', ['retention_months' => 12, 'action' => 'anonymise'])->getStatusCode(), 'audit rows are immutable');
        $this->assertSame(422, $this->api('PUT', '/retention/nonsense', ['retention_months' => 12])->getStatusCode());
        $this->assertSame(422, $this->api('PUT', '/retention/customers_inactive', ['retention_months' => 0])->getStatusCode());

        $old = $this->customer(1, ['name' => 'Dormant']);
        DB::table('customers')->where('id', $old->id)->update(['created_at' => '2015-01-01 00:00:00']);
        $active = $this->customer(1, ['name' => 'Active']);
        DB::table('customers')->where('id', $active->id)->update(['created_at' => '2015-01-01 00:00:00']);
        Invoice::factory()->create(['company_id' => 1, 'customer_id' => $active->id]);

        $set = $this->api('PUT', '/retention/customers_inactive', ['retention_months' => 60, 'action' => 'review', 'statutory_basis' => 'Companies Act / GST: 8 years for books']);
        $this->assertSame(200, $set->getStatusCode(), $set->getContent());

        $due = collect($this->api('GET', '/retention/due')->json('data'))->firstWhere('category', 'customers_inactive');
        $this->assertSame([$old->id], $due['sample_ids'], 'only the customer without recent documents is due');
        $this->assertSame('Dormant', Customer::find($old->id)->name, 'the report never changes data');
        $this->assertNull(Customer::find($old->id)->anonymised_at);

        $this->assertCount(1, $this->audit('privacy.retention.set'));
        $this->assertSame(1, count($this->api('GET', '/retention')->json('data')));
    }

    // ------------------------------------------------------------------ settings

    public function test_settings_store_grievance_officer_and_notice_version(): void
    {
        $res = $this->api('PUT', '/settings', ['privacy_grievance_officer_name' => 'A. Officer', 'privacy_grievance_officer_email' => 'dpo@example.com', 'privacy_notice_version' => 'v3', 'privacy_request_sla_days' => 15]);
        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $this->assertSame('dpo@example.com', $this->api('GET', '/settings')->json('data.privacy_grievance_officer_email'));
        $this->assertSame(15, $this->api('GET', '/overview')->json('data.request_sla_days'));
        $this->assertSame(422, $this->api('PUT', '/settings', ['privacy_grievance_officer_email' => 'not-an-email'])->getStatusCode());
    }

    public function test_module_still_works_with_the_tenant_scope_switched_on(): void
    {
        $this->grandfather([1, 2]);
        config(['tenancy.scope.enabled' => true]);
        $c = $this->customer();

        $r = $this->openRequest('ACCESS', $c->id);
        $this->assertSame(200, $this->api('GET', '/requests/'.$r['id'])->getStatusCode());
        $this->assertSame(404, $this->api('GET', '/requests/'.$r['id'], [], $this->userB, 2)->getStatusCode());
        $this->assertSame(200, $this->api('POST', "/requests/{$r['id']}/complete")->getStatusCode());
    }

    // ------------------------------------------------------------------ clock (pure)

    public function test_clock_helpers(): void
    {
        $r = new PrivacyRequest(['status' => 'received', 'due_at' => Carbon::parse('2026-12-31 00:00:00')]);

        $this->assertSame('on_track', Clock::requestState($r, '2026-12-01')['state']);
        $this->assertSame('due_soon', Clock::requestState($r, '2026-12-27')['state']);
        $this->assertSame('overdue', Clock::requestState($r, '2027-01-02')['state']);
        $this->assertLessThan(0, Clock::requestState($r, '2027-01-02')['days_left']);

        $r->extended_until = Carbon::parse('2027-01-15 00:00:00');
        $this->assertSame('on_track', Clock::requestState($r, '2027-01-02')['state']);

        $r->status = 'completed';
        $this->assertSame('closed', Clock::requestState($r, '2027-06-01')['state']);
        $this->assertSame('2026-12-04 09:00:00', Clock::breachDueAt('2026-12-01 09:00:00')->format('Y-m-d H:i:s'));
    }
}
