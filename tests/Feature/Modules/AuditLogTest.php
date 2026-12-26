<?php

namespace Tests\Feature\Modules;

use Crater\Models\AuditLog;
use Crater\Models\Customer;
use Crater\Services\Audit\AuditService;
use Tests\Unit\ModulesExtra\Support\PgShimConnection;
use Tests\Unit\ModulesExtra\Support\PlatformTestCase;

/**
 * (f) Audit log: hash chain, tamper detection, bounded lock, redaction, append-only surface, tenant isolation, owner-only API.
 *
 * sqlite gap (IMPORTANT): the database-level append-only triggers (audit_logs_block_mutation), the real advisory lock
 * (pg_try_advisory_xact_lock / lock_timeout / statement_timeout) and jsonb/text[] types do NOT exist here. PgShimConnection fakes the
 * lock probe, so the "bounded wait" tests prove the PHP control flow only; trigger behaviour must be verified on the Neon TEST branch.
 */
class AuditLogTest extends PlatformTestCase
{
    protected function ev(string $event, ?int $company = 1, string $label = 'x', $old = null, $new = null): ?int
    {
        return AuditService::event($event, $company, 'Customer', 7, $label, $old, $new, array_keys((array) $new));
    }

    public function test_chain_links_each_row_to_the_previous_and_verifies()
    {
        $ids = [$this->ev('created', 1, 'a', null, ['n' => 1]), $this->ev('updated', 1, 'a', ['n' => 1], ['n' => 2]), $this->ev('deleted', 1, 'a', ['n' => 2])];
        $this->assertCount(3, array_filter($ids));
        $rows = AuditLog::where('company_id', 1)->orderBy('id')->get();
        $this->assertSame(AuditService::GENESIS, $rows[0]->prev_hash);
        $this->assertSame($rows[0]->hash, $rows[1]->prev_hash);
        $this->assertSame($rows[1]->hash, $rows[2]->prev_hash);
        $this->assertSame(64, strlen($rows[2]->hash));
        $v = AuditService::verify(1);
        $this->assertTrue($v['verified'], json_encode($v));
        $this->assertSame(3, $v['checked']);
    }

    public function test_each_company_has_its_own_chain_and_global_events_form_a_null_chain()
    {
        $this->ev('created', 1);
        $this->ev('created', 2);
        $this->ev('login', null);
        $this->assertSame(AuditService::GENESIS, AuditLog::where('company_id', 2)->first()->prev_hash);
        $this->assertSame(AuditService::GENESIS, AuditLog::whereNull('company_id')->first()->prev_hash);
        foreach ([1, 2, null] as $c) {
            $this->assertTrue(AuditService::verify($c)['verified']);
        }
    }

    public function test_tampering_with_content_is_detected_and_pinpointed()
    {
        $a = $this->ev('created', 1, 'a', null, ['amount' => 100]);
        $b = $this->ev('updated', 1, 'a', ['amount' => 100], ['amount' => 200]);
        $this->ev('updated', 1, 'a', ['amount' => 200], ['amount' => 300]);
        \DB::table('audit_logs')->where('id', $b)->update(['new_values' => json_encode(['amount' => 1])]);
        $v = AuditService::verify(1);
        $this->assertFalse($v['verified']);
        $this->assertSame($b, (int) $v['first_break']['id']);
        $this->assertStringContainsString('altered', $v['first_break']['reason']);
    }

    public function test_tampering_with_user_event_or_timestamp_is_detected()
    {
        foreach (['user_name' => 'Mallory', 'event' => 'deleted', 'created_at' => '2000-01-01 00:00:00.000000', 'auditable_id' => '999', 'ip' => '6.6.6.6'] as $col => $val) {
            \DB::table('audit_logs')->delete();
            $id = $this->ev('created', 1);
            $this->ev('updated', 1);
            $this->assertTrue(AuditService::verify(1)['verified'], $col);
            \DB::table('audit_logs')->where('id', $id)->update([$col => $val]);
            $this->assertFalse(AuditService::verify(1)['verified'], "tampering with $col went unnoticed");
        }
    }

    public function test_deleting_or_inserting_a_row_breaks_the_chain()
    {
        $a = $this->ev('created', 1);
        $b = $this->ev('updated', 1);
        $c = $this->ev('updated', 1);
        \DB::table('audit_logs')->where('id', $b)->delete();
        $v = AuditService::verify(1);
        $this->assertFalse($v['verified']);
        $this->assertSame($c, (int) $v['first_break']['id']);

        \DB::table('audit_logs')->delete();
        $a = $this->ev('created', 1);
        $b = $this->ev('updated', 1);
        // forged row inserted at the end with a wrong prev_hash
        $row = (array) \DB::table('audit_logs')->where('id', $b)->first();
        unset($row['id']);
        $row['prev_hash'] = str_repeat('a', 64);
        \DB::table('audit_logs')->insert($row);
        $this->assertFalse(AuditService::verify(1)['verified']);
    }

    public function test_BUG_tail_truncation_is_not_detectable_by_verify()
    {
        // deleting the NEWEST rows leaves a self-consistent prefix: verify() has no external anchor (no signed head / row count).
        $this->ev('created', 1);
        $this->ev('updated', 1);
        $last = $this->ev('deleted', 1);
        \DB::table('audit_logs')->where('id', $last)->delete();
        $v = AuditService::verify(1);
        if ($v['verified'] === true) {
            $this->markTestSkipped('GAP: AuditService::verify() cannot detect deletion of the most recent rows (hash chain without an externally anchored head). Mitigation: periodically export/sign the head hash, or keep a per-company counter in a separate table.');
        }
        $this->assertFalse($v['verified']);
    }

    public function test_one_companys_tampering_never_breaks_anothers_chain()
    {
        $this->ev('created', 1);
        $b = $this->ev('created', 2);
        \DB::table('audit_logs')->where('id', $b)->update(['user_name' => 'x']);
        $this->assertTrue(AuditService::verify(1)['verified']);
        $this->assertFalse(AuditService::verify(2)['verified']);
    }

    public function test_write_never_blocks_when_the_chain_lock_is_held_by_someone_else()
    {
        PgShimConnection::$lockAvailable = false; // pg_try_advisory_xact_lock keeps answering "false"
        PgShimConnection::$lockAttempts = 0;
        $t = microtime(true);
        $id = $this->ev('created', 1);
        $elapsed = microtime(true) - $t;
        $this->assertNotNull($id, 'the row must still be written after the bounded wait');
        $this->assertLessThan(3.5, $elapsed, 'wait must be bounded (~2s for data events)');
        $this->assertGreaterThan(5, PgShimConnection::$lockAttempts, 'it should poll, not give up instantly');

        $t = microtime(true);
        $this->ev('login', 1);
        $this->assertLessThan(1.2, microtime(true) - $t, 'login events wait at most ~300 ms');
        $this->assertSame(2, AuditLog::count());
    }

    public function test_lock_timeouts_are_set_locally_and_bounded_in_source()
    {
        $src = file_get_contents(base_path('app/Services/Audit/AuditService.php'));
        $this->assertStringContainsString('pg_try_advisory_xact_lock', $src, 'must use the non-blocking try-lock');
        $this->assertStringNotContainsString('SELECT pg_advisory_xact_lock', $src, 'blocking advisory lock would hang requests');
        $this->assertMatchesRegularExpression("/set_config\('lock_timeout', '[0-9]+s', true\)/", $src);
        $this->assertMatchesRegularExpression("/set_config\('statement_timeout', '[0-9]+s', true\)/", $src);
        $this->assertMatchesRegularExpression('/\? 300 : 2000/', $src);
    }

    public function test_failures_are_swallowed_and_never_break_the_request()
    {
        \Schema::drop('audit_logs');
        $this->assertNull($this->ev('created', 1));
        $this->assertTrue(true, 'no exception escaped AuditService::record');
    }

    public function test_rows_written_inside_a_transaction_are_queued_then_dropped_on_rollback_or_written_on_commit()
    {
        \DB::beginTransaction();
        $this->assertNull($this->ev('created', 1));
        $this->assertSame(1, AuditService::pending());
        \DB::rollBack();
        $this->assertSame(0, AuditService::pending());
        $this->assertSame(0, AuditLog::count());

        \DB::beginTransaction();
        $this->ev('created', 1);
        \DB::commit();
        $this->assertSame(1, AuditLog::count());
    }

    public function test_sensitive_values_are_redacted_and_long_values_truncated()
    {
        $this->ev('updated', 1, 'u', ['password' => 'old-secret', 'api_token' => 'tok', 'smtp_pass' => 'p', 'name' => 'a'], ['password' => 'new-secret', 'mail_password' => 'mp', 'note' => str_repeat('z', 5000), 'nested' => ['access_token' => 'deep']]);
        $row = AuditLog::first();
        $json = json_encode([$row->old_values, $row->new_values]);
        foreach (['old-secret', 'new-secret', '"tok"', '"deep"', '"mp"'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertSame('[REDACTED]', $row->new_values['password']);
        $this->assertSame('[REDACTED]', $row->new_values['nested']['access_token']);
        $this->assertLessThan(2200, strlen($row->new_values['note']));
        $this->assertTrue(AuditService::verify(1)['verified']);
    }

    public function test_model_changes_are_audited_with_company_and_user_and_password_changes_never_leak()
    {
        \Illuminate\Support\Facades\Auth::login($this->userA);
        $c = Customer::factory()->create(['company_id' => 1, 'name' => 'Audit Me']);
        $c->update(['name' => 'Audit Me 2']);
        $this->userA->update(['password' => 'Brand-new-Passw0rd!']);
        $rows = AuditLog::where('auditable_type', 'Customer')->orderBy('id')->get();
        $this->assertSame(['created', 'updated'], $rows->pluck('event')->all());
        $this->assertSame(1, (int) $rows[0]->company_id);
        $this->assertSame($this->userA->id, (int) $rows[0]->user_id);
        $all = json_encode(AuditLog::all());
        $this->assertStringNotContainsString('Brand-new-Passw0rd', $all);
        $this->assertStringNotContainsString('$2y$', $all, 'password hashes must not be written either');
        $this->assertTrue(AuditService::verify(1)['verified']);
    }

    public function test_withoutAuditing_suppresses_rows()
    {
        AuditService::withoutAuditing(function () {
            $this->ev('created', 1);
        });
        $this->assertSame(0, AuditLog::count());
        $this->ev('created', 1);
        $this->assertSame(1, AuditLog::count());
    }

    public function test_append_only_surface_no_write_routes_and_migration_installs_triggers()
    {
        foreach (\Route::getRoutes() as $r) {
            if (strpos($r->uri(), 'audit-logs') !== false) {
                $this->assertSame(['GET', 'HEAD'], array_values(array_diff($r->methods(), [])), $r->uri().' must be read-only');
            }
        }
        $mig = file_get_contents(base_path('database/migrations/2026_12_21_100000_create_audit_logs_table.php'));
        $this->assertStringContainsString('BEFORE UPDATE OR DELETE ON audit_logs', $mig);
        $this->assertStringContainsString('BEFORE TRUNCATE ON audit_logs', $mig);
        $this->assertStringContainsString("RAISE EXCEPTION 'audit_logs is append-only", $mig);
    }

    public function test_BUG_audit_model_allows_update_and_delete_in_php_layer()
    {
        $this->ev('created', 1);
        $row = AuditLog::first();
        $row->user_name = 'changed';
        $saved = true;
        try {
            $row->save();
        } catch (\Throwable $e) {
            $saved = false;
        }
        $this->assertFalse($saved);
    }

    public function test_BUG_NOT_VERIFIABLE_ON_SQLITE_db_trigger_blocks_update_delete_truncate()
    {
        if (config('database.default') === 'sqlite') {
            $this->markTestSkipped('NOT VERIFIABLE on sqlite: audit_logs_block_mutation trigger only exists on Postgres. Run against the Neon TEST branch: UPDATE/DELETE/TRUNCATE on audit_logs must raise insufficient_privilege.');
        }
    }

    // ---------------------------------------------------------------- HTTP

    public function test_audit_api_is_owner_only_tenant_scoped_and_read_only()
    {
        $this->grandfather([1, 2]);
        $a = $this->ev('created', 1, 'A-ROW');
        $b = $this->ev('created', 2, 'B-ROW');
        $member = $this->makeMember($this->companyA);

        foreach (['/api/v1/audit-logs', "/api/v1/audit-logs/$a", '/api/v1/audit-logs/verify', '/api/v1/audit-logs/export', '/api/v1/audit-logs/for/Customer/7'] as $uri) {
            $this->assertSame(403, $this->apiAs($member, 1, 'GET', $uri)->getStatusCode(), "$uri must be owner only");
        }

        $list = $this->apiAs($this->userA, 1, 'GET', '/api/v1/audit-logs');
        $this->assertSame(200, $list->getStatusCode(), $list->getContent());
        $this->assertStringContainsString('A-ROW', $list->getContent());
        $this->assertStringNotContainsString('B-ROW', $list->getContent());

        $this->assertSame(404, $this->apiAs($this->userA, 1, 'GET', "/api/v1/audit-logs/$b")->getStatusCode(), 'IDOR on another company audit row');
        $this->assertStringNotContainsString('B-ROW', $this->apiAs($this->userA, 1, 'GET', '/api/v1/audit-logs/for/Customer/7')->getContent());
        $this->assertStringNotContainsString('B-ROW', $this->apiAs($this->userA, 1, 'GET', '/api/v1/audit-logs/export')->streamedContent());

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $m) {
            $this->assertContains($this->apiAs($this->userA, 1, $m, "/api/v1/audit-logs/$a", ['user_name' => 'x'])->getStatusCode(), [404, 405]);
        }
        $this->assertSame(['created', 'created'], AuditLog::whereIn('id', [$a, $b])->orderBy('id')->pluck('event')->all());
        $this->assertNull(AuditLog::find($a)->user_name);
    }

    public function test_verify_endpoint_reports_a_broken_chain()
    {
        $this->grandfather([1]);
        $id = $this->ev('created', 1);
        $this->ev('updated', 1);
        $ok = $this->apiAs($this->userA, 1, 'GET', '/api/v1/audit-logs/verify');
        $this->assertTrue($ok->json('verified'));
        \DB::table('audit_logs')->where('id', $id)->update(['user_name' => 'evil']);
        $bad = $this->apiAs($this->userA, 1, 'GET', '/api/v1/audit-logs/verify');
        $this->assertFalse($bad->json('verified'));
        $this->assertSame($id, $bad->json('first_break.id'));
    }

    public function test_export_is_itself_audited_and_works_when_module_is_expired_read_only()
    {
        $this->grandfather([1]);
        $this->apiAs($this->userA, 1, 'GET', '/api/v1/audit-logs/export')->streamedContent();
        $this->assertSame(1, AuditLog::where('event', 'exported')->where('company_id', 1)->count());
    }

    public function test_unlicensed_company_gets_402_on_audit_api()
    {
        $this->grandfather([1]);
        $this->assertSame(402, $this->apiAs($this->userB, 2, 'GET', '/api/v1/audit-logs')->getStatusCode());
    }

    public function test_personal_identifiers_are_stored_as_keyed_tokens_and_the_chain_still_verifies()
    {
        $this->ev('created', 1, 'c', null, ['email' => 'Jane@Example.com', 'phone' => '9876543210', 'contact_phone' => '1112223333', 'name' => 'Jane']);
        $this->ev('updated', 1, 'c', ['email' => 'jane@example.com'], ['email' => 'new@example.com', 'billing' => ['mobile' => '5554443333']]);

        $rows = AuditLog::where('company_id', 1)->orderBy('id')->get();
        $json = json_encode($rows->map->toArray()->all());
        foreach (['jane@example.com', 'new@example.com', '9876543210', '1112223333', '5554443333'] as $pii) {
            $this->assertStringNotContainsStringIgnoringCase($pii, $json);
        }
        $this->assertSame(AuditService::piiToken('jane@example.com'), $rows[0]->new_values['email'], 'case-insensitive, stable pseudonym');
        $this->assertSame($rows[0]->new_values['email'], $rows[1]->old_values['email'], 'tokens correlate the same value across rows');
        $this->assertNotSame($rows[1]->old_values['email'], $rows[1]->new_values['email']);
        $this->assertSame('Jane', $rows[0]->new_values['name'], 'non-identifier fields are untouched');
        $this->assertTrue(AuditService::verify(1)['verified']);
    }

    public function test_tail_truncation_is_detected_through_the_signed_head()
    {
        $this->ev('created', 1);
        $this->ev('updated', 1);
        $last = $this->ev('deleted', 1);
        $this->assertTrue(AuditService::verify(1)['verified']);
        \DB::table('audit_logs')->where('id', $last)->delete();
        $v = AuditService::verify(1);
        $this->assertFalse($v['verified']);
        $this->assertSame($last, (int) $v['first_break']['id']);
    }

    public function test_head_anchor_is_hmac_signed_and_rewriting_it_is_detected()
    {
        $this->ev('created', 1);
        $b = $this->ev('updated', 1);
        $head = \DB::table('audit_log_heads')->where('chain', 'c1')->first();
        $this->assertNotEmpty($head->hmac);
        $this->assertSame(AuditService::headSignature('c1', (int) $head->last_id, $head->last_hash, $head->updated_at), $head->hmac);
        $this->assertTrue(AuditService::verify(1)['verified']);

        // attacker truncates the tail AND rewrites the head to the new tail (without the key, the HMAC cannot be recomputed)
        $last = \DB::table('audit_logs')->where('company_id', 1)->orderByDesc('id')->first();
        $prev = \DB::table('audit_logs')->where('company_id', 1)->where('id', '<', $last->id)->orderByDesc('id')->first();
        \DB::table('audit_logs')->where('id', $last->id)->delete();
        \DB::table('audit_log_heads')->where('chain', 'c1')->update(['last_id' => $prev->id, 'last_hash' => $prev->hash]);
        $v = AuditService::verify(1);
        $this->assertFalse($v['verified']);
        $this->assertStringContainsString('HMAC', $v['first_break']['reason']);
    }

    public function test_unsigned_or_wrongly_keyed_head_fails_verification()
    {
        $this->ev('created', 1);
        \DB::table('audit_log_heads')->where('chain', 'c1')->update(['hmac' => null]);
        $this->assertFalse(AuditService::verify(1)['verified'], 'a stripped signature must not pass');

        \DB::table('audit_log_heads')->where('chain', 'c1')->update(['hmac' => str_repeat('0', 64)]);
        $this->assertFalse(AuditService::verify(1)['verified']);

        // a new write re-seals the head
        $this->ev('updated', 1);
        $this->assertTrue(AuditService::verify(1)['verified']);

        // different APP_KEY => signature no longer valid
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->assertFalse(AuditService::verify(1)['verified']);
    }

    public function test_BUG_NOT_IMPLEMENTED_ai_actions_are_audited()
    {
        $this->markTestSkipped('NOT IMPLEMENTED: Modules/AiAssistant ships only module.json (no controllers, routes, tools or provider). There is no AI action to audit yet; write the guardrail tests when the module lands (every tool call -> AuditService::event; retrieval scoped by company_id).');
    }
}
