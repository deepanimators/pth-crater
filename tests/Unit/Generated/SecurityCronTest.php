<?php

namespace Tests\Unit\Generated;

use Crater\Models\Estimate;
use Crater\Models\Invoice;
use Crater\Support\Cron\CronLease;
use Crater\Support\Cron\SchedulerRunner;
use Crater\Support\Security\Totp;
use Tests\Support\SqliteTestCase;

/** Covers Totp, CronLease, SchedulerRunner sweeps, check:* console commands */
class SecurityCronTest extends SqliteTestCase
{
    private const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; // "12345678901234567890"

    public function test_totp_rfc6238_vectors_truncated_to_six_digits(): void
    {
        // RFC 6238 appendix B (SHA-1): 94287082, 07081804, 14050471, 89005924 -> last 6 digits
        foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924'] as $t => $code) {
            $this->assertSame($code, Totp::code(self::RFC_SECRET, Totp::currentStep($t)));
        }
    }

    public function test_totp_verify_window_replay_step_and_format(): void
    {
        $t = 1111111109;
        $step = Totp::currentStep($t);
        $this->assertSame($step, Totp::verify(self::RFC_SECRET, '081804', $t));
        $this->assertSame($step, Totp::verify(self::RFC_SECRET, '081 804', $t), 'whitespace tolerated');
        $this->assertSame($step, Totp::verify(self::RFC_SECRET, '081804', $t + 30), '+1 step drift ok');
        $this->assertNull(Totp::verify(self::RFC_SECRET, '081804', $t + 90), 'outside window');
        $this->assertNull(Totp::verify(self::RFC_SECRET, '12345', $t));
        $this->assertNull(Totp::verify(self::RFC_SECRET, 'abcdef', $t));
    }

    public function test_totp_base32_roundtrip_secret_and_uri(): void
    {
        $this->assertSame('12345678901234567890', Totp::base32Decode(self::RFC_SECRET));
        $this->assertSame(self::RFC_SECRET, Totp::base32Encode('12345678901234567890'));
        $s = Totp::generateSecret();
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $s);
        $this->assertNotSame($s, Totp::generateSecret());
        $uri = Totp::uri('ABC', 'a@b.com', 'TUC Book');
        $this->assertStringStartsWith('otpauth://totp/TUC%20Book%3Aa%40b.com?secret=ABC&issuer=TUC%20Book', $uri);
    }

    public function test_cron_lease_exclusive_until_released_or_expired(): void
    {
        $a = new CronLease('job');
        $b = new CronLease('job');
        $this->assertTrue($a->acquire(60));
        $this->assertFalse($b->acquire(60), 'held lease is exclusive');
        $a->release(['ok' => 1]);
        $row = \DB::table('cron_leases')->where('name', 'job')->first();
        $this->assertSame(0, (int) $row->locked_until);
        $this->assertSame('{"ok":1}', $row->last_result);
        $this->assertTrue($b->acquire(60));
        // an expired lease is taken over
        \DB::table('cron_leases')->where('name', 'job')->update(['locked_until' => time() - 5]);
        $this->assertTrue((new CronLease('job'))->acquire(60));
        // a different lease name is independent
        $this->assertTrue((new CronLease('other'))->acquire(60));
    }

    public function test_cron_lease_release_by_non_owner_is_noop(): void
    {
        $a = new CronLease('j2');
        $a->acquire(60);
        (new CronLease('j2'))->release();
        $this->assertGreaterThan(time(), (int) \DB::table('cron_leases')->where('name', 'j2')->value('locked_until'));
    }

    public function test_cron_lease_waits_then_gives_up(): void
    {
        (new CronLease('j3'))->acquire(60);
        $t = microtime(true);
        $this->assertFalse((new CronLease('j3'))->acquire(60, 0.3));
        $this->assertGreaterThanOrEqual(0.25, microtime(true) - $t);
    }

    private function call(SchedulerRunner $r, string $m)
    {
        $ref = new \ReflectionMethod($r, $m);
        $ref->setAccessible(true);

        return $ref->invoke($r);
    }

    public function test_scheduler_overdue_and_expired_sweeps(): void
    {
        $y = date('Y-m-d', strtotime('-3 days'));
        $f = date('Y-m-d', strtotime('+3 days'));
        $late = $this->row('invoices', ['company_id' => 1, 'status' => 'SENT', 'due_date' => $y, 'overdue' => false, 'invoice_number' => 'A']);
        $draft = $this->row('invoices', ['company_id' => 1, 'status' => 'DRAFT', 'due_date' => $y, 'overdue' => false, 'invoice_number' => 'B']);
        $future = $this->row('invoices', ['company_id' => 1, 'status' => 'SENT', 'due_date' => $f, 'overdue' => false, 'invoice_number' => 'C']);
        $done = $this->row('invoices', ['company_id' => 1, 'status' => 'COMPLETED', 'due_date' => $y, 'overdue' => false, 'invoice_number' => 'D']);
        $e1 = $this->row('estimates', ['company_id' => 1, 'status' => 'SENT', 'expiry_date' => $y, 'estimate_number' => 'E1']);
        $e2 = $this->row('estimates', ['company_id' => 1, 'status' => 'ACCEPTED', 'expiry_date' => $y, 'estimate_number' => 'E2']);
        $e3 = $this->row('estimates', ['company_id' => 1, 'status' => 'SENT', 'expiry_date' => $f, 'estimate_number' => 'E3']);

        $r = new SchedulerRunner();
        $this->assertSame(['marked' => 1, 'truncated' => false], $this->call($r, 'overdueInvoices'));
        $this->assertSame(['marked' => 0, 'truncated' => false], $this->call($r, 'overdueInvoices'), 'idempotent');
        $this->assertTrue((bool) \DB::table('invoices')->where('id', $late)->value('overdue'));
        foreach ([$draft, $future, $done] as $id) {
            $this->assertFalse((bool) \DB::table('invoices')->where('id', $id)->value('overdue'));
        }
        $this->assertSame(['marked' => 1, 'truncated' => false], $this->call($r, 'expiredEstimates'));
        $this->assertSame('EXPIRED', \DB::table('estimates')->where('id', $e1)->value('status'));
        $this->assertSame('ACCEPTED', \DB::table('estimates')->where('id', $e2)->value('status'));
        $this->assertSame('SENT', \DB::table('estimates')->where('id', $e3)->value('status'));
    }

    public function test_scheduler_housekeeping_purges_expired_rows(): void
    {
        $this->row('idempotency_keys', ['key_hash' => 'old', 'expires_at' => date('Y-m-d H:i:s', time() - 100)]);
        $this->row('idempotency_keys', ['key_hash' => 'new', 'expires_at' => date('Y-m-d H:i:s', time() + 1000)]);
        $out = $this->call(new SchedulerRunner(), 'housekeeping');
        $this->assertSame(1, $out['idempotency_keys']);
        $this->assertSame(1, \DB::table('idempotency_keys')->count());
    }

    public function test_check_invoice_status_command_marks_overdue(): void
    {
        $y = date('Y-m-d', strtotime('-3 days'));
        $id = $this->row('invoices', ['company_id' => 1, 'status' => 'SENT', 'due_date' => $y, 'overdue' => false, 'invoice_number' => 'A']);
        $this->assertSame(0, \Artisan::call('check:invoices:status'));
        $this->assertTrue((bool) Invoice::find($id)->overdue);
    }

    public function test_check_estimate_status_command_expires(): void
    {
        $y = date('Y-m-d', strtotime('-3 days'));
        $id = $this->row('estimates', ['company_id' => 1, 'status' => 'SENT', 'expiry_date' => $y, 'estimate_number' => 'E']);
        $this->assertSame(0, \Artisan::call('check:estimates:status'));
        $this->assertSame(Estimate::STATUS_EXPIRED, Estimate::find($id)->status);
    }
}
