<?php

namespace Crater\Services\Accounting;

use Crater\Support\Modules\ModuleGate;
use Illuminate\Support\Facades\DB;

/**
 * Table-backed retry queue for ledger postings that failed after the request had been answered.
 * Fed by PostingQueue::flush on failure, drained by the HTTP scheduler (SchedulerRunner::posting_outbox).
 * Every method tolerates a missing table (migration not yet applied): the outbox then silently does nothing
 * and the old behaviour (log + `accounting:backfill`) remains.
 */
class PostingOutbox
{
    public const MAX_ATTEMPTS = 8;
    public const CLAIM_SECONDS = 300;

    /** Seconds to wait before attempt number $attempts (1-based): 1m, 2m, 4m ... capped at 6h. */
    public static function backoff(int $attempts): int
    {
        return min(21600, 60 * (2 ** max(0, $attempts - 1)));
    }

    public static function enqueue(int $companyId, string $type, int $id, string $error = '', string $status = 'pending'): void
    {
        try {
            $now = now()->toDateTimeString();
            $row = ['status' => $status, 'attempts' => 0, 'available_at' => $now, 'last_error' => substr($error, 0, 500), 'updated_at' => $now];
            $key = ['company_id' => $companyId, 'source_type' => $type, 'source_id' => $id];

            if (! DB::table('posting_outbox')->where($key)->update($row)) {
                DB::table('posting_outbox')->insertOrIgnore($key + $row + ['created_at' => $now]);
            }
        } catch (\Throwable $e) {
            // outbox unavailable: never break the request
        }
    }

    public static function complete(int $companyId, string $type, int $id): void
    {
        try {
            DB::table('posting_outbox')->where(['company_id' => $companyId, 'source_type' => $type, 'source_id' => $id])->delete();
        } catch (\Throwable $e) {
        }
    }

    /** Atomically claim due rows (lease via available_at) and return them. */
    public function claim(int $limit): array
    {
        $now = now()->toDateTimeString();
        $lease = now()->addSeconds(self::CLAIM_SECONDS)->toDateTimeString();
        $claimed = [];

        $due = DB::table('posting_outbox')
            ->where(function ($q) use ($now) {
                $q->where('status', 'pending')->orWhere('status', 'processing');
            })
            ->where('available_at', '<=', $now)
            ->orderBy('id')->limit($limit)->get();

        foreach ($due as $row) {
            // compare-and-swap on id + status + available_at: only one runner wins a row
            $won = DB::table('posting_outbox')->where('id', $row->id)->where('status', $row->status)
                ->where('available_at', $row->available_at)
                ->update(['status' => 'processing', 'available_at' => $lease, 'attempts' => $row->attempts + 1, 'updated_at' => $now]);

            if ($won) {
                $row->attempts++;
                $claimed[] = $row;
            }
        }

        return $claimed;
    }

    /**
     * Process due rows within the time budget.
     *
     * @return array{done:int,retry:int,blocked:int,dead:int,skipped:int,truncated:bool}
     */
    public function drain(float $seconds = 20, int $limit = 25): array
    {
        $out = ['done' => 0, 'retry' => 0, 'blocked' => 0, 'dead' => 0, 'skipped' => 0, 'truncated' => false];
        $deadline = microtime(true) + $seconds;
        $posting = app(PostingService::class);

        try {
            $rows = $this->claim($limit);
        } catch (\Throwable $e) {
            return $out + ['error' => 'outbox table missing'];
        }

        foreach ($rows as $row) {
            if (microtime(true) >= $deadline) {
                // give the claim back untouched so the next run takes it
                DB::table('posting_outbox')->where('id', $row->id)->update(['status' => 'pending', 'available_at' => now()->toDateTimeString(), 'attempts' => max(0, $row->attempts - 1)]);
                $out['truncated'] = true;
                continue;
            }

            $companyId = (int) $row->company_id;

            if (! $posting->enabled($companyId) || ! PostingQueue::moduleAllows($companyId)) {
                self::complete($companyId, $row->source_type, (int) $row->source_id);
                $out['skipped']++;
                continue;
            }

            try {
                $posting->{'sync'.ucfirst($row->source_type)}((int) $row->source_id, $companyId);
                self::complete($companyId, $row->source_type, (int) $row->source_id);
                $out['done']++;
            } catch (PeriodLockedException $e) {
                $this->park($row, 'blocked', $e->getMessage());
                $out['blocked']++;
            } catch (\Throwable $e) {
                if ($row->attempts >= self::MAX_ATTEMPTS) {
                    $this->park($row, 'dead', $e->getMessage());
                    $out['dead']++;
                } else {
                    DB::table('posting_outbox')->where('id', $row->id)->update([
                        'status' => 'pending',
                        'available_at' => now()->addSeconds(self::backoff((int) $row->attempts))->toDateTimeString(),
                        'last_error' => substr($e->getMessage(), 0, 500),
                        'updated_at' => now()->toDateTimeString(),
                    ]);
                    $out['retry']++;
                }
            }
        }

        return $out;
    }

    protected function park(object $row, string $status, string $error): void
    {
        DB::table('posting_outbox')->where('id', $row->id)->update([
            'status' => $status, 'last_error' => substr($error, 0, 500), 'updated_at' => now()->toDateTimeString(),
        ]);
    }
}
