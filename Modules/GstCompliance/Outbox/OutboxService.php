<?php

namespace Modules\GstCompliance\Outbox;

use Crater\Support\Modules\ModuleGate;
use Illuminate\Support\Facades\DB;
use Modules\GstCompliance\Gsp\GspException;

/**
 * Durable job queue in `gst_outbox` for hosts without queue workers (Vercel): rows are produced by requests and drained by the
 * scheduler trigger (SchedulerRunner task `gst_compliance`) or by an owner pressing "retry now".
 *
 *  - claim       compare-and-swap UPDATE (pending -> processing, lease `locked_until`), so two triggers never run a job twice;
 *                a crashed run's lease expires and the job becomes claimable again
 *  - backoff     config gst_compliance.outbox_backoff (seconds) per attempt; attempts >= max -> dead
 *  - idempotency (company_id, idempotency_key) is unique; enqueue of an existing key returns the existing job
 *  - module gate rows of companies that are not entitled (write access) are skipped and stay pending (fail-open on gate errors)
 */
class OutboxService
{
    /** @var array<string,OutboxHandler> */
    private $handlers = [];
    /** @var callable|null function(int $companyId): bool */
    private $gate;
    /** @var callable|null returns unix time, for tests */
    public $clock;

    public function register(string $type, OutboxHandler $handler): self
    {
        $this->handlers[$type] = $handler;

        return $this;
    }

    public function useGate(?callable $gate): self
    {
        $this->gate = $gate;

        return $this;
    }

    private function now(): int
    {
        return $this->clock ? (int) call_user_func($this->clock) : time();
    }

    public function enqueue(int $companyId, string $type, ?string $subjectType, ?int $subjectId, array $payload, string $idempotencyKey): int
    {
        $existing = DB::table('gst_outbox')->where('company_id', $companyId)->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return (int) $existing->id;
        }

        return (int) DB::table('gst_outbox')->insertGetId([
            'company_id' => $companyId, 'type' => $type, 'subject_type' => $subjectType, 'subject_id' => $subjectId,
            'idempotency_key' => $idempotencyKey, 'payload' => json_encode($payload), 'status' => 'pending',
            'attempts' => 0, 'max_attempts' => (int) config('gst_compliance.outbox_max_attempts', 8),
            'next_attempt_at' => 0, 'locked_until' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Owner action: put a dead (or waiting) job back in line immediately. Only within its own company. */
    public function retry(int $companyId, int $id): bool
    {
        return (bool) DB::table('gst_outbox')->where('id', $id)->where('company_id', $companyId)->whereIn('status', ['dead', 'pending'])
            ->update(['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => 0, 'locked_until' => 0, 'last_error' => null, 'updated_at' => now()]);
    }

    /**
     * @return array{processed:int,done:int,retry:int,dead:int,skipped:int,truncated:bool}
     */
    public function process(float $budgetSeconds = 30.0, ?int $companyId = null): array
    {
        $started = microtime(true);
        $out = ['processed' => 0, 'done' => 0, 'retry' => 0, 'dead' => 0, 'skipped' => 0, 'truncated' => false];
        $now = $this->now();

        $q = DB::table('gst_outbox')->where(function ($w) use ($now) {
            $w->where(function ($a) use ($now) {
                $a->where('status', 'pending')->where('next_attempt_at', '<=', $now);
            })->orWhere(function ($a) use ($now) {
                $a->where('status', 'processing')->where('locked_until', '<', $now);
            });
        })->orderBy('id')->limit((int) config('gst_compliance.outbox_batch', 20));
        if ($companyId !== null) {
            $q->where('company_id', $companyId);
        }

        foreach ($q->get() as $job) {
            if (microtime(true) - $started > $budgetSeconds) {
                $out['truncated'] = true;
                break;
            }

            if (! $this->allowed((int) $job->company_id)) {
                $out['skipped']++;
                continue;
            }

            if (! $this->claim($job, $now)) {
                continue; // another trigger took it
            }

            $out['processed']++;
            $out[$this->run($job)]++;
        }

        return $out;
    }

    private function allowed(int $companyId): bool
    {
        try {
            return $this->gate ? (bool) call_user_func($this->gate, $companyId) : ModuleGate::allows('gst-compliance', $companyId, true);
        } catch (\Throwable $e) {
            return true; // fail-open like the posting observers
        }
    }

    private function claim(object $job, int $now): bool
    {
        return (bool) DB::table('gst_outbox')->where('id', $job->id)
            ->where(function ($w) use ($now) {
                $w->where(function ($a) use ($now) {
                    $a->where('status', 'pending')->where('next_attempt_at', '<=', $now);
                })->orWhere(function ($a) use ($now) {
                    $a->where('status', 'processing')->where('locked_until', '<', $now);
                });
            })
            ->update(['status' => 'processing', 'locked_until' => $now + (int) config('gst_compliance.outbox_lock_seconds', 120),
                'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);
    }

    /** @return string done|retry|dead */
    private function run(object $job): string
    {
        $job = DB::table('gst_outbox')->where('id', $job->id)->first();
        $payload = json_decode($job->payload, true) ?: [];
        $handler = $this->handlers[$job->type] ?? null;

        try {
            if (! $handler) {
                throw new GspException(GspException::PERMANENT, 'No handler registered for '.$job->type);
            }
            $result = $handler->handle($job, $payload);
            DB::table('gst_outbox')->where('id', $job->id)->update(['status' => 'done', 'result' => json_encode($result), 'last_error' => null,
                'last_error_kind' => null, 'locked_until' => 0, 'updated_at' => now()]);

            return 'done';
        } catch (GspException $e) {
            return $this->fail($job, $payload, $handler, $e->kind, $e->getMessage(), $e->retryable(), $e->retryAfter);
        } catch (\Throwable $e) {
            // an unexpected bug: keep it retryable a few times (the cause may be a deploy in progress) but record the class only
            return $this->fail($job, $payload, $handler, 'transient', get_class($e).': '.mb_substr($e->getMessage(), 0, 200), true, null);
        }
    }

    private function fail(object $job, array $payload, ?OutboxHandler $handler, string $kind, string $message, bool $retryable, ?int $retryAfter): string
    {
        $message = mb_substr($message, 0, 500);

        if ($retryable && $job->attempts < $job->max_attempts) {
            $schedule = (array) config('gst_compliance.outbox_backoff', [60, 300, 900]);
            $delay = max((int) ($schedule[min($job->attempts - 1, count($schedule) - 1)] ?? 60), (int) $retryAfter);
            DB::table('gst_outbox')->where('id', $job->id)->update(['status' => 'pending', 'next_attempt_at' => $this->now() + $delay,
                'locked_until' => 0, 'last_error' => $message, 'last_error_kind' => $kind, 'updated_at' => now()]);

            return 'retry';
        }

        DB::table('gst_outbox')->where('id', $job->id)->update(['status' => 'dead', 'locked_until' => 0, 'last_error' => $message,
            'last_error_kind' => $kind, 'updated_at' => now()]);

        try {
            if ($handler) {
                $handler->failed($job, $payload, $message);
            }
        } catch (\Throwable $e) {
        }

        return 'dead';
    }
}
