<?php

namespace Modules\PublicApi\Support;

use Crater\Models\Customer;
use Crater\Models\Estimate;
use Crater\Models\Expense;
use Crater\Models\Invoice;
use Crater\Models\Payment;
use Crater\Support\Modules\ModuleGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Modules\PublicApi\Models\WebhookDelivery;
use Modules\PublicApi\Models\WebhookEndpoint;

/**
 * Outbound webhooks, outbox style.
 *
 *  emit()   — called by model observers INSIDE the business transaction: one `pending` row per subscribed endpoint
 *             (so a rolled-back invoice never produces an event). Never throws.
 *  drain()  — called by SchedulerRunner (HTTP cron trigger, no workers on Vercel). Claims rows with a compare-and-swap
 *             lease, renders the payload from the CURRENT state of the resource, signs and POSTs it.
 *  retries  — exponential backoff (config retry_schedule), dead after max_attempts; dead rows can be replayed.
 *
 * Request headers: TUCBook-Event, TUCBook-Event-Id, TUCBook-Delivery, TUCBook-Signature: t=<unix>,v1=<hmac_sha256_hex>
 * where the HMAC (key = endpoint secret) covers "<t>.<raw body>".
 */
class WebhookDispatcher
{
    protected const RESOURCE_CLASSES = [
        'customer' => Customer::class, 'invoice' => Invoice::class, 'estimate' => Estimate::class,
        'payment' => Payment::class, 'expense' => Expense::class,
    ];

    protected const RESOURCE_WITH = ['invoice' => ['items'], 'estimate' => ['items']];

    protected static $tablesReady;

    public static function tablesReady(): bool
    {
        if (self::$tablesReady === null) {
            try {
                self::$tablesReady = Schema::hasTable('public_api_webhook_deliveries') && Schema::hasTable('public_api_webhook_endpoints');
            } catch (\Throwable $e) {
                return false;
            }
        }

        return self::$tablesReady;
    }

    /** For tests that migrate after boot. */
    public static function forgetState(): void
    {
        self::$tablesReady = null;
    }

    // -- enqueue ------------------------------------------------------------------------------------

    /** @return int number of deliveries enqueued */
    public static function emit(?int $companyId, string $type, string $resourceType, ?int $resourceId, ?array $snapshot = null): int
    {
        if (! $companyId || ! isset(WebhookCatalog::EVENTS[$type])) {
            return 0;
        }

        try {
            if (! self::tablesReady() || ! ModuleGate::allows('public-api', $companyId, true)) {
                return 0;
            }

            $endpoints = WebhookEndpoint::where('company_id', $companyId)->where('status', 'active')->get()
                ->filter(function ($e) use ($type) {
                    return $e->subscribesTo($type);
                });

            if ($endpoints->isEmpty()) {
                return 0;
            }

            $eventId = 'evt_'.bin2hex(random_bytes(12));
            $now = now();
            $n = 0;

            foreach ($endpoints as $endpoint) {
                if (self::coalesced($endpoint->id, $type, $resourceType, $resourceId)) {
                    continue;
                }

                WebhookDelivery::create([
                    'company_id' => $companyId, 'endpoint_id' => $endpoint->id, 'event_id' => $eventId,
                    'event_type' => $type, 'resource_type' => $resourceType, 'resource_id' => $resourceId,
                    'snapshot' => $snapshot ? json_encode($snapshot) : null,
                    'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => $now,
                ]);
                $n++;
            }

            return $n;
        } catch (\Throwable $e) {
            return 0; // an outbox problem must never break the business write
        }
    }

    /** `*.updated` is redundant while an unsent created/updated event of the same resource exists: payloads are rendered at send time. */
    protected static function coalesced(int $endpointId, string $type, string $resourceType, ?int $resourceId): bool
    {
        if (! $resourceId || substr($type, -8) !== '.updated') {
            return false;
        }

        return WebhookDelivery::where('endpoint_id', $endpointId)->where('resource_type', $resourceType)
            ->where('resource_id', $resourceId)->where('status', 'pending')->where('attempts', 0)
            ->whereIn('event_type', [$type, $resourceType.'.created'])->exists();
    }

    /** "Send test event" / ping, addressed to one endpoint regardless of its subscription list. */
    public static function ping(WebhookEndpoint $endpoint): WebhookDelivery
    {
        return WebhookDelivery::create([
            'company_id' => $endpoint->company_id, 'endpoint_id' => $endpoint->id, 'event_id' => 'evt_'.bin2hex(random_bytes(12)),
            'event_type' => 'ping', 'resource_type' => null, 'resource_id' => null,
            'snapshot' => json_encode(['message' => 'This is a test event from TUC Book.']),
            'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now(),
        ]);
    }

    public static function replay(WebhookDelivery $delivery): WebhookDelivery
    {
        return WebhookDelivery::create([
            'company_id' => $delivery->company_id, 'endpoint_id' => $delivery->endpoint_id, 'event_id' => $delivery->event_id,
            'event_type' => $delivery->event_type, 'resource_type' => $delivery->resource_type, 'resource_id' => $delivery->resource_id,
            'snapshot' => $delivery->getAttributes()['snapshot'] ?? null,
            'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now(), 'replay_of' => $delivery->id,
        ]);
    }

    // -- drain --------------------------------------------------------------------------------------

    public function drain(float $budgetSeconds = 30, int $batch = 25): array
    {
        $started = microtime(true);
        $out = ['delivered' => 0, 'failed' => 0, 'dead' => 0, 'deferred' => 0, 'truncated' => false];

        if (! self::tablesReady()) {
            return $out + ['skipped' => 'tables_missing'];
        }

        $due = WebhookDelivery::where('status', 'pending')->where('locked_until', '<', time())
            ->where(function ($q) {
                $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now());
            })->orderBy('id')->limit($batch)->get();

        foreach ($due as $delivery) {
            if ($budgetSeconds - (microtime(true) - $started) < (int) config('public_api.delivery_timeout', 10) + 2) {
                $out['truncated'] = true;
                break;
            }

            if (! $this->claim($delivery)) {
                continue;
            }

            $result = $this->deliver($delivery);
            $out[$result]++;
        }

        if ($due->count() === $batch) {
            $out['truncated'] = true;
        }

        $out['pruned'] = $this->prune();

        return $out;
    }

    protected function claim(WebhookDelivery $d): bool
    {
        $until = time() + 120;
        $won = (bool) DB::table('public_api_webhook_deliveries')->where('id', $d->id)->where('status', 'pending')
            ->where('locked_until', '<', time())->update(['locked_until' => $until]);

        if ($won) {
            // keep the model in step with the row, otherwise the later `locked_until => 0` is not dirty and never written
            $d->setAttribute('locked_until', $until);
            $d->syncOriginal();
        }

        return $won;
    }

    /** @return string delivered|failed|dead|deferred */
    public function deliver(WebhookDelivery $d): string
    {
        $endpoint = WebhookEndpoint::where('company_id', $d->company_id)->find($d->endpoint_id);

        if (! $endpoint || $endpoint->status !== 'active') {
            return $this->finish($d, null, null, 'endpoint_disabled', 'dead', 0, null);
        }

        // licence lapsed: keep the event, look again later (does not consume an attempt)
        if (! ModuleGate::allows('public-api', (int) $d->company_id, true)) {
            $d->update(['next_attempt_at' => now()->addHour(), 'locked_until' => 0, 'last_error' => 'module_not_licensed']);

            return 'deferred';
        }

        try {
            $target = Ssrf::validate($endpoint->url);
        } catch (\InvalidArgumentException $e) {
            return $this->finish($d, $endpoint, null, 'blocked:'.$e->getMessage(), 'dead', 0, null);
        }

        $body = $this->payload($d);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $endpoint->secret());

        $started = microtime(true);
        $status = null;
        $error = null;

        try {
            $ip = $target['ips'][0];
            $pin = [CURLOPT_RESOLVE => [$target['host'].':'.$target['port'].':'.$ip]];

            $response = Http::withOptions(['allow_redirects' => false, 'connect_timeout' => 4, 'curl' => $pin])
                ->timeout((int) config('public_api.delivery_timeout', 10))
                ->withHeaders([
                    'User-Agent' => 'TUCBook-Webhooks/1',
                    'TUCBook-Event' => $d->event_type,
                    'TUCBook-Event-Id' => $d->event_id,
                    'TUCBook-Delivery' => (string) $d->id,
                    'TUCBook-Signature' => 't='.$timestamp.',v1='.$signature,
                ])->withBody($body, 'application/json')->post($endpoint->url);

            $status = $response->status();
            if (! $response->successful()) {
                $error = 'http_'.$status;
            }
        } catch (\Throwable $e) {
            $error = 'transport: '.substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 200);
        }

        $ms = (int) round((microtime(true) - $started) * 1000);

        return $this->finish($d, $endpoint, $status, $error, $error === null ? 'delivered' : 'retry', $ms, $timestamp);
    }

    protected function finish(WebhookDelivery $d, ?WebhookEndpoint $endpoint, ?int $status, ?string $error, string $outcome, int $ms, $ts): string
    {
        $attempt = (int) $d->attempts + 1;
        $update = [
            'attempts' => $attempt, 'last_status_code' => $status, 'last_error' => $error ? substr($error, 0, 300) : null,
            'last_duration_ms' => $ms, 'locked_until' => 0,
        ];

        if ($outcome === 'delivered') {
            $update += ['status' => 'delivered', 'delivered_at' => now(), 'next_attempt_at' => null];
            $result = 'delivered';
        } elseif ($outcome === 'dead' || $attempt >= (int) config('public_api.max_attempts', 8)) {
            $update += ['status' => 'dead', 'next_attempt_at' => null];
            $result = 'dead';
        } else {
            $schedule = (array) config('public_api.retry_schedule', [60]);
            $wait = $schedule[min($attempt, count($schedule)) - 1];
            $update += ['next_attempt_at' => now()->addSeconds($wait)];
            $result = 'failed';
        }

        $d->update($update);
        DB::table('public_api_webhook_attempts')->insert([
            'delivery_id' => $d->id, 'attempt' => $attempt, 'status_code' => $status,
            'error' => $error ? substr($error, 0, 300) : null, 'duration_ms' => $ms, 'created_at' => now(),
        ]);

        if ($endpoint && $outcome !== 'dead') {
            $this->trackEndpoint($endpoint, $outcome === 'delivered');
        }

        return $result;
    }

    protected function trackEndpoint(WebhookEndpoint $endpoint, bool $ok): void
    {
        if ($ok) {
            if ($endpoint->consecutive_failures) {
                $endpoint->update(['consecutive_failures' => 0]);
            }

            return;
        }

        $failures = (int) $endpoint->consecutive_failures + 1;
        $update = ['consecutive_failures' => $failures];

        if ($failures >= (int) config('public_api.disable_after_failures', 25)) {
            $update += ['status' => 'disabled', 'disabled_reason' => 'too_many_failures'];
        }

        $endpoint->update($update);
    }

    // -- payload ------------------------------------------------------------------------------------

    public function payload(WebhookDelivery $d): string
    {
        $object = $this->renderObject($d);
        $event = [
            'id' => $d->event_id, 'object' => 'event', 'api_version' => 'v1', 'type' => $d->event_type,
            'created' => optional($d->created_at)->toIso8601String(), 'data' => ['object' => $object],
        ];

        $json = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        if (strlen($json) > (int) config('public_api.max_payload_bytes', 65536)) {
            $event['data']['object'] = array_filter(['id' => $d->resource_id ? (int) $d->resource_id : null, 'truncated' => true]);
            $event['truncated'] = true;
            $json = json_encode($event, JSON_UNESCAPED_SLASHES);
        }

        return $json;
    }

    protected function renderObject(WebhookDelivery $d): array
    {
        $class = self::RESOURCE_CLASSES[$d->resource_type] ?? null;

        if ($class && $d->resource_id) {
            $model = $class::query()->where('company_id', $d->company_id)->with(self::RESOURCE_WITH[$d->resource_type] ?? [])->find($d->resource_id);
            if ($model) {
                return Serializer::resource($d->resource_type, $model);
            }
        }

        $snapshot = json_decode((string) ($d->getAttributes()['snapshot'] ?? ''), true);

        return is_array($snapshot) ? $snapshot : array_filter(['id' => $d->resource_id ? (int) $d->resource_id : null]);
    }

    // -- housekeeping -------------------------------------------------------------------------------

    protected function prune(): int
    {
        try {
            $before = now()->subDays((int) config('public_api.retention_days', 30));
            $ids = DB::table('public_api_webhook_deliveries')->whereIn('status', ['delivered', 'dead'])
                ->where('created_at', '<', $before)->orderBy('id')->limit(500)->pluck('id')->all();

            if ($ids) {
                DB::table('public_api_webhook_attempts')->whereIn('delivery_id', $ids)->delete();
                DB::table('public_api_webhook_deliveries')->whereIn('id', $ids)->delete();
            }

            return count($ids);
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
