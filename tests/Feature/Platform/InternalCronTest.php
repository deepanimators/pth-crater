<?php

namespace Tests\Feature\Platform;

use Carbon\Carbon;
use Crater\Models\RecurringInvoice;
use Crater\Support\Cron\CronLease;
use Crater\Support\Cron\SchedulerRunner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** C2: HTTP scheduler endpoint, lease lock, recurring-invoice claim (sqlite, no real invoices). */
class InternalCronTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        (include_once base_path('database/migrations/2026_12_24_000000_create_idempotency_and_webhook_inbox_tables.php'));
        (new \CreateIdempotencyAndWebhookInboxTables())->up();
        (include_once base_path('database/migrations/2026_12_24_100000_create_usage_spool_table.php'));
        (new \CreateUsageSpoolTable())->up();

        Schema::create('settings', function ($t) {
            $t->id();
            $t->string('option');
            $t->text('value')->nullable();
            $t->timestamps();
        });
        Schema::create('invoices', function ($t) {
            $t->id();
            $t->string('status')->nullable();
            $t->boolean('overdue')->default(false);
            $t->date('due_date')->nullable();
            $t->timestamps();
        });
        Schema::create('estimates', function ($t) {
            $t->id();
            $t->string('status')->nullable();
            $t->date('expiry_date')->nullable();
            $t->timestamps();
        });
        Schema::create('recurring_invoices', function ($t) {
            $t->id();
            $t->string('status')->default('ACTIVE');
            $t->string('frequency')->default('0 0 * * *');
            $t->dateTime('starts_at')->nullable();
            $t->dateTime('next_invoice_at')->nullable();
        });
    }

    protected function recurring(string $next, string $status = 'ACTIVE'): int
    {
        return DB::table('recurring_invoices')->insertGetId([
            'status' => $status, 'frequency' => '0 0 * * *',
            'starts_at' => '2026-01-01 00:00:00', 'next_invoice_at' => $next,
        ]);
    }

    protected function runner(&$generated, bool $fail = false): SchedulerRunner
    {
        $generated = [];

        return new class($generated, $fail) extends SchedulerRunner {
            public $out;
            public $fail;

            public function __construct(&$out, $fail)
            {
                $this->out = &$out;
                $this->fail = $fail;
            }

            public function prime()
            {
                $this->started = microtime(true);
                $this->budget = 40;
            }

            protected function generate(RecurringInvoice $r): void
            {
                if ($this->fail) {
                    throw new \RuntimeException('boom');
                }
                $this->out[] = $r->id;
                // like the real generateInvoice(): drags next_invoice_at back to a past date
                DB::table('recurring_invoices')->where('id', $r->id)->update(['next_invoice_at' => '2026-01-02 00:00:00']);
            }
        };
    }

    public function test_endpoint_is_404_without_secret_or_with_a_wrong_one_and_runs_with_the_right_one()
    {
        config(['cron.secret' => '']);
        $this->getJson('/internal/cron/run')->assertStatus(404);

        config(['cron.secret' => 's3cret']);
        $this->getJson('/internal/cron/run')->assertStatus(404);
        $this->getJson('/internal/cron/run', ['Authorization' => 'Bearer nope'])->assertStatus(404);

        $r = $this->getJson('/internal/cron/run', ['Authorization' => 'Bearer s3cret'])->assertOk();
        $this->assertSame('done', $r->json('status'));
        $this->assertArrayHasKey('recurring_invoices', $r->json('tasks'));
        $this->assertSame(['marked' => 0, 'truncated' => false], $r->json('tasks.overdue_invoices'));
        $this->assertFalse($r->json('tasks.module_refresh.ok'));          // not connected: reported, not fatal
        $this->assertSame('not_connected', $r->json('tasks.module_refresh.error'));

        $this->postJson('/internal/cron/run', [], ['X-Cron-Secret' => 's3cret'])->assertOk();
    }

    public function test_second_trigger_while_running_answers_busy_and_lease_is_released_after()
    {
        config(['cron.secret' => 's3cret']);
        $held = new CronLease('scheduler');
        $this->assertTrue($held->acquire(120));

        $r = $this->getJson('/internal/cron/run?x=1', ['Authorization' => 'Bearer s3cret']);
        $this->assertSame('busy', $r->json('status'));

        $held->release();
        $this->assertSame('done', (new SchedulerRunner())->run(5)['status']);
        $this->assertSame(0, (int) DB::table('cron_leases')->value('locked_until')); // released
    }

    public function test_lease_expires_on_its_own_and_has_one_owner_at_a_time()
    {
        $a = new CronLease('x');
        $b = new CronLease('x');
        $this->assertTrue($a->acquire(60));
        $this->assertFalse($b->acquire(60, 0.3)); // waits ~0.3 s then gives up
        DB::table('cron_leases')->where('name', 'x')->update(['locked_until' => time() - 1]); // owner crashed
        $this->assertTrue($b->acquire(60));
    }

    public function test_recurring_invoices_are_generated_once_and_rescheduled_in_the_future()
    {
        $due = $this->recurring('2026-12-20 00:00:00');
        $future = $this->recurring('2027-06-01 00:00:00');
        $paused = $this->recurring('2026-12-20 00:00:00', 'ON_HOLD');

        $runner = $this->runner($generated);
        $runner->prime();
        $now = Carbon::parse('2026-12-21 10:00:00');

        $res = $runner->recurringInvoices($now);
        $this->assertSame(['generated' => 1, 'failed' => 0, 'skipped' => 0], $res);
        $this->assertSame([$due], $generated);

        $next = DB::table('recurring_invoices')->where('id', $due)->value('next_invoice_at');
        $this->assertSame('2026-12-22 00:00:00', $next);

        // retry / overlapping trigger: nothing is due any more -> idempotent
        $again = $runner->recurringInvoices($now);
        $this->assertSame(0, $again['generated']);
        $this->assertSame([$due], $generated);
        $this->assertSame('2027-06-01 00:00:00', DB::table('recurring_invoices')->where('id', $future)->value('next_invoice_at'));
        $this->assertSame('2026-12-20 00:00:00', DB::table('recurring_invoices')->where('id', $paused)->value('next_invoice_at'));
    }

    public function test_failed_generation_restores_the_schedule_so_the_next_run_retries()
    {
        $id = $this->recurring('2026-12-20 00:00:00');
        $runner = $this->runner($generated, true);
        $runner->prime();

        $res = $runner->recurringInvoices(Carbon::parse('2026-12-21 10:00:00'));

        $this->assertSame(1, $res['failed']);
        $this->assertSame('2026-12-20 00:00:00', DB::table('recurring_invoices')->where('id', $id)->value('next_invoice_at'));
    }

    public function test_overdue_sweep_marks_only_unpaid_past_due_invoices_and_budget_is_enforced()
    {
        DB::table('invoices')->insert([
            ['status' => 'SENT', 'overdue' => false, 'due_date' => '2020-01-01'],
            ['status' => 'DRAFT', 'overdue' => false, 'due_date' => '2020-01-01'],
            ['status' => 'SENT', 'overdue' => false, 'due_date' => '2999-01-01'],
        ]);

        $res = (new SchedulerRunner())->run(30);
        $this->assertSame(1, $res['tasks']['overdue_invoices']['marked']);
        $this->assertSame(1, DB::table('invoices')->where('overdue', true)->count());

        // a budget that is already used up skips the work and reports truncation
        $tiny = new class extends SchedulerRunner {
            protected function timeLeft(): float
            {
                return 0;
            }
        };
        $r = $tiny->run(1);
        $this->assertTrue($r['truncated']);
        $this->assertSame(['skipped' => 'budget'], $r['tasks']['recurring_invoices']);
    }

    public function test_housekeeping_purges_expired_idempotency_rows()
    {
        DB::table('idempotency_keys')->insert([
            'key_hash' => 'a', 'request_hash' => 'b', 'method' => 'POST', 'path' => 'x', 'expires_at' => '2020-01-01 00:00:00',
        ]);
        $r = (new SchedulerRunner())->run(30);
        $this->assertSame(1, $r['tasks']['housekeeping']['idempotency_keys']);
    }

    public function test_vercel_cron_entry_exists_and_points_at_the_route()
    {
        $json = json_decode(file_get_contents(base_path('vercel.json')), true);
        $this->assertSame('/internal/cron/run', $json['crons'][0]['path']);
        $this->assertSame(1, count(explode(' ', $json['crons'][0]['schedule'])) > 4 ? 1 : 0);
    }
}
