<?php

namespace Crater\Support\Modules;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * C4 — metering spool. `record()` is a cheap local INSERT (never throws, never calls the network);
 * `flush()` ships pending events to POST /usage in batches of <= 40 KB / <= 500 events (the Vercel edge
 * rejects bigger bodies) with a stable per-batch Idempotency-Key, and backs off exponentially on failure
 * (1 min -> 6 h) so a Hub outage just means "spooled, retried later". Event ids are unique in the spool
 * and on the Hub, so nothing is double counted.
 */
class UsageReporter
{
    public const MAX_BATCH_BYTES = 40000;
    public const MAX_BATCH_EVENTS = 500;
    public const MAX_ATTEMPTS = 25;

    protected $client;
    protected $settings;
    protected $entitlements;

    public function __construct(MarketplaceClient $client, MarketplaceSettings $settings, EntitlementService $entitlements)
    {
        $this->client = $client;
        $this->settings = $settings;
        $this->entitlements = $entitlements;
    }

    /** Spool one usage event. Returns its event id, or null if the spool is unavailable. */
    public function record(string $module, string $metric, float $qty = 1, ?int $companyId = null, array $dims = [], ?string $eventId = null): ?string
    {
        try {
            $id = $eventId ?: 'evt_'.str_replace('-', '', (string) Str::uuid());
            $stamp = date('Y-m-d H:i:s');

            DB::table('usage_spool')->insertOrIgnore([
                'event_id' => substr($id, 0, 64), 'module' => substr($module, 0, 64), 'metric' => substr($metric, 0, 64),
                'qty' => $qty, 'company_handle' => $companyId ? $this->entitlements->companyHandle($companyId) : null,
                'dims' => $dims ? json_encode($dims) : null, 'occurred_at' => $stamp, 'created_at' => $stamp, 'updated_at' => $stamp,
            ]);

            return $id;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Send what is due. @return array{sent:int,batches:int,failed_batches:int,pending:int,truncated?:bool}
     */
    public function flush(float $timeBudget = 30): array
    {
        $out = ['sent' => 0, 'batches' => 0, 'failed_batches' => 0, 'pending' => 0];

        try {
            if (! $this->entitlements->connected()) {
                $out['pending'] = (int) DB::table('usage_spool')->whereNull('sent_at')->count();

                return $out + ['skipped' => 'not_connected'];
            }

            $deadline = microtime(true) + $timeBudget;

            while (microtime(true) < $deadline) {
                $rows = DB::table('usage_spool')->whereNull('sent_at')->where('attempts', '<', self::MAX_ATTEMPTS)
                    ->where('next_attempt_at', '<=', time())->orderBy('id')->limit(self::MAX_BATCH_EVENTS)->get();

                if ($rows->isEmpty()) {
                    break;
                }

                [$events, $ids] = $this->buildBatch($rows);
                $key = 'batch_'.hash('sha256', implode(',', $ids));
                $response = $this->client->usage($events, $key);
                $out['batches']++;

                if ($response['ok']) {
                    DB::table('usage_spool')->whereIn('id', $ids)->update(['sent_at' => date('Y-m-d H:i:s'), 'last_error' => null]);
                    $out['sent'] += count($ids);
                    continue;
                }

                $out['failed_batches']++;
                $this->backoff($ids, (string) ($response['error'] ?? 'send_failed'), $rows->whereIn('id', $ids));

                break; // the Hub is down or refusing: stop, retry on the next trigger
            }

            // spool hygiene: sent rows are only needed briefly for support
            DB::table('usage_spool')->whereNotNull('sent_at')->where('sent_at', '<', date('Y-m-d H:i:s', time() - 7 * 86400))->limit(1000)->delete();

            $out['pending'] = (int) DB::table('usage_spool')->whereNull('sent_at')->count();
        } catch (\Throwable $e) {
            $out['error'] = substr($e->getMessage(), 0, 160);
        }

        return $out;
    }

    /** @return array{0:array,1:int[]} events of one batch (JSON body <= MAX_BATCH_BYTES) and their row ids */
    public function buildBatch($rows): array
    {
        $events = [];
        $ids = [];
        $size = strlen('{"events":[]}');

        foreach ($rows as $row) {
            $event = array_filter([
                'id' => $row->event_id, 'module' => $row->module, 'metric' => $row->metric,
                'qty' => $row->qty + 0, 'company' => $row->company_handle,
                'at' => date('c', strtotime($row->occurred_at)),
                'dims' => $row->dims ? json_decode($row->dims, true) : null,
            ], function ($v) {
                return $v !== null;
            });

            $len = strlen(json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) + 1;

            if ($events && $size + $len > self::MAX_BATCH_BYTES) {
                break; // a single oversized event still goes alone rather than blocking the spool forever
            }

            $events[] = $event;
            $ids[] = $row->id;
            $size += $len;
        }

        return [$events, $ids];
    }

    protected function backoff(array $ids, string $error, $rows): void
    {
        foreach ($rows as $row) {
            $attempts = (int) $row->attempts + 1;
            $delay = min(21600, 60 * (2 ** min($attempts - 1, 9)));

            DB::table('usage_spool')->where('id', $row->id)->update([
                'attempts' => $attempts, 'next_attempt_at' => time() + $delay, 'last_error' => substr($error, 0, 120),
            ]);
        }
    }
}
