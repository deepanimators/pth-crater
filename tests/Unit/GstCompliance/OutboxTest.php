<?php

namespace Tests\Unit\GstCompliance;

use Illuminate\Support\Facades\DB;
use Modules\GstCompliance\Gsp\GspException;
use Modules\GstCompliance\Outbox\OutboxHandler;
use Modules\GstCompliance\Outbox\OutboxRunner;
use Modules\GstCompliance\Outbox\OutboxService;

class OutboxTest extends GstComplianceTestCase
{
    /** @var OutboxService */
    private $outbox;
    private $calls = [];
    private $failed = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->outbox = app(OutboxService::class);
        $test = $this;
        $this->outbox->register('test.job', new class($test) implements OutboxHandler {
            private $t;

            public function __construct($t)
            {
                $this->t = $t;
            }

            public function handle(object $row, array $payload): array
            {
                return $this->t->runJob($row, $payload);
            }

            public function failed(object $row, array $payload, string $message): void
            {
                $this->t->markFailed($row, $message);
            }
        });
    }

    public $behaviour;

    public function runJob($row, $payload): array
    {
        $this->calls[] = $row->id;
        if ($this->behaviour) {
            return call_user_func($this->behaviour, $row, count($this->calls));
        }

        return ['ok' => true];
    }

    public function markFailed($row, $message): void
    {
        $this->failed[] = [$row->id, $message];
    }

    public function test_enqueue_is_idempotent_per_company_and_key()
    {
        $a = $this->outbox->enqueue(1, 'test.job', 'x', 1, ['a' => 1], 'k1');
        $b = $this->outbox->enqueue(1, 'test.job', 'x', 1, ['a' => 1], 'k1');
        $c = $this->outbox->enqueue(2, 'test.job', 'x', 1, ['a' => 1], 'k1');

        $this->assertSame($a, $b);
        $this->assertNotSame($a, $c, 'same key in another company is a different job');
        $this->assertSame(2, DB::table('gst_outbox')->count());
    }

    public function test_success_marks_done_and_does_not_run_twice()
    {
        $this->outbox->enqueue(1, 'test.job', null, null, [], 'k1');
        $this->assertSame(1, $this->drain()['done']);
        $this->assertSame(0, $this->drain()['processed']);
        $this->assertSame([1], $this->calls);
        $this->assertSame('done', DB::table('gst_outbox')->value('status'));
    }

    public function test_backoff_schedule_and_dead_letter_after_max_attempts()
    {
        config(['gst_compliance.outbox_max_attempts' => 4, 'gst_compliance.outbox_backoff' => [60, 300, 900]]);
        $this->behaviour = function () {
            throw new GspException('transient', 'down');
        };
        $this->outbox->enqueue(1, 'test.job', null, null, [], 'k1');

        $expectedDelays = [60, 300, 900];
        foreach ($expectedDelays as $i => $delay) {
            $start = $this->now;
            $r = $this->drain();
            $this->assertSame(1, $r['retry'], 'attempt '.($i + 1));
            $this->assertSame($start + $delay, (int) DB::table('gst_outbox')->value('next_attempt_at'));
            $this->now += $delay;
        }

        $this->assertSame(1, $this->drain()['dead'], 'fourth failure exhausts max_attempts');
        $job = DB::table('gst_outbox')->first();
        $this->assertSame('dead', $job->status);
        $this->assertSame(4, (int) $job->attempts);
        $this->assertCount(1, $this->failed);
        $this->assertSame(0, $this->drain()['processed']);
    }

    public function test_non_retryable_errors_go_dead_immediately_and_unexpected_exceptions_are_retried()
    {
        $this->behaviour = function ($row) {
            throw new GspException('validation', 'bad data');
        };
        $this->outbox->enqueue(1, 'test.job', null, null, [], 'k1');
        $this->assertSame(1, $this->drain()['dead']);
        $this->assertSame('validation', DB::table('gst_outbox')->value('last_error_kind'));

        $this->behaviour = function () {
            throw new \RuntimeException('boom with password=hunter2');
        };
        $this->outbox->enqueue(1, 'test.job', null, null, [], 'k2');
        $this->assertSame(1, $this->drain()['retry']);
        $this->assertSame('transient', DB::table('gst_outbox')->where('idempotency_key', 'k2')->value('last_error_kind'));
    }

    public function test_retry_after_header_extends_the_delay()
    {
        $this->behaviour = function () {
            throw new GspException('rate_limit', 'slow down', null, 600);
        };
        $this->outbox->enqueue(1, 'test.job', null, null, [], 'k1');
        $this->drain();
        $this->assertSame($this->now + 600, (int) DB::table('gst_outbox')->value('next_attempt_at'));
    }

    public function test_claim_lease_prevents_double_processing_and_expires_after_a_crash()
    {
        $id = $this->outbox->enqueue(1, 'test.job', null, null, [], 'k1');

        // another trigger has claimed it and is still running
        DB::table('gst_outbox')->where('id', $id)->update(['status' => 'processing', 'locked_until' => $this->now + 100, 'attempts' => 1]);
        $this->assertSame(0, $this->drain()['processed']);

        // that run died: the lease expires and the job is picked up again
        $this->now += 200;
        $this->assertSame(1, $this->drain()['done']);
        $this->assertSame(2, (int) DB::table('gst_outbox')->value('attempts'));
    }

    public function test_jobs_of_companies_without_module_access_are_skipped_and_kept()
    {
        $this->outbox->useGate(function ($companyId) {
            return $companyId === 1;
        });
        $this->outbox->enqueue(1, 'test.job', null, null, [], 'a');
        $this->outbox->enqueue(2, 'test.job', null, null, [], 'b');

        $r = $this->drain();
        $this->assertSame(1, $r['done']);
        $this->assertSame(1, $r['skipped']);
        $this->assertSame('pending', DB::table('gst_outbox')->where('company_id', 2)->value('status'));

        // a gate that throws must not stop the queue (fail-open, like the posting observers)
        $this->outbox->useGate(function () {
            throw new \RuntimeException('entitlement tables missing');
        });
        $this->assertSame(1, $this->drain()['done']);
    }

    public function test_run_now_is_limited_to_one_company_and_retry_cannot_cross_tenants()
    {
        $this->outbox->enqueue(1, 'test.job', null, null, [], 'a');
        $this->outbox->enqueue(2, 'test.job', null, null, [], 'b');

        $this->assertSame(1, $this->drain(2)['done']);
        $this->assertSame('pending', DB::table('gst_outbox')->where('company_id', 1)->value('status'));

        DB::table('gst_outbox')->where('company_id', 2)->update(['status' => 'dead']);
        $this->assertFalse($this->outbox->retry(1, (int) DB::table('gst_outbox')->where('company_id', 2)->value('id')), 'company 1 cannot touch company 2 jobs');
        $this->assertTrue($this->outbox->retry(2, (int) DB::table('gst_outbox')->where('company_id', 2)->value('id')));
        $this->assertSame('pending', DB::table('gst_outbox')->where('company_id', 2)->value('status'));
    }

    public function test_unknown_job_type_dies_without_crashing_the_run()
    {
        $this->outbox->enqueue(1, 'nope.nothing', null, null, [], 'x');
        $this->assertSame(1, $this->drain()['dead']);
    }

    public function test_scheduler_task_runs_the_outbox_and_survives_a_missing_migration()
    {
        $this->outbox->enqueue(1, 'test.job', null, null, [], 'a');
        $r = OutboxRunner::run(30.0);
        $this->assertSame(1, $r['done']);
        $this->assertArrayHasKey('ewb_expired', $r);

        \Illuminate\Support\Facades\Schema::drop('gst_outbox');
        $this->assertSame(['skipped' => 'not_migrated'], OutboxRunner::run(30.0));
    }

    public function test_scheduler_runner_exposes_the_gst_compliance_task()
    {
        $runner = new class extends \Crater\Support\Cron\SchedulerRunner {
            public function names(): array
            {
                return array_keys($this->taskList());
            }
        };
        $this->assertContains('gst_compliance', $runner->names());
    }
}
