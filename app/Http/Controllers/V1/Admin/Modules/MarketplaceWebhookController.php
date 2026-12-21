<?php

namespace Crater\Http\Controllers\V1\Admin\Modules;

use Crater\Http\Controllers\Controller;
use Crater\Models\LicenceEvent;
use Crater\Support\Modules\EntitlementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * POST /api/v1/marketplace/webhook — Hub -> product events (docs/marketplace, contract section 6).
 *
 * Signed like Standard Webhooks with the install secret issued at registration:
 *   webhook-id, webhook-timestamp, webhook-signature: "v1,<base64 hmac-sha256(secret, id.timestamp.body)>"
 * Replay protection: timestamp within +-5 minutes AND unique (provider, event_id) in `webhook_inbox`.
 * Webhooks are only hints: the handler answers 2xx immediately and, after the response, PULLS the
 * licence (EntitlementService::refresh) — the signed licence stays the single source of truth.
 */
class MarketplaceWebhookController extends Controller
{
    public const WINDOW = 300;

    /** Event types that make us re-pull the licence. */
    public const REFRESH_EVENTS = ['entitlement.updated', 'subscription.past_due', 'subscription.cancelled', 'licence.revoked'];

    public function __invoke(Request $request, EntitlementService $entitlements)
    {
        $secret = (string) $entitlements->settings()->installSecret();

        // Not connected / no secret issued: the endpoint does not exist.
        abort_if($secret === '', 404);

        $id = (string) $request->header('webhook-id');
        $ts = (string) $request->header('webhook-timestamp');
        $sig = (string) $request->header('webhook-signature');
        $body = $request->getContent();

        if ($id === '' || ! ctype_digit($ts) || $sig === '' || strlen($body) > 65536) {
            return response()->json(['error' => 'bad_request'], 400);
        }

        if (abs(time() - (int) $ts) > self::WINDOW) {
            return response()->json(['error' => 'stale_timestamp'], 400);
        }

        if (! self::validSignature($secret, $id, $ts, $body, $sig)) {
            LicenceEvent::record('webhook_bad_signature', null, ['id' => substr($id, 0, 64)]);

            return response()->json(['error' => 'bad_signature'], 401);
        }

        $payload = json_decode($body, true);
        if (! is_array($payload)) {
            return response()->json(['error' => 'bad_json'], 400);
        }

        $type = substr((string) ($payload['type'] ?? ''), 0, 80);
        $stamp = date('Y-m-d H:i:s');

        try {
            $inserted = DB::table('webhook_inbox')->insertOrIgnore([
                'provider' => 'marketplace', 'event_id' => substr($id, 0, 128), 'type' => $type,
                'status' => 'received', 'payload' => $body, 'received_at' => $stamp,
                'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'inbox_unavailable'], 503); // sender retries
        }

        if (! $inserted) {
            return response()->json(['ok' => true, 'duplicate' => true]);
        }

        if (! in_array($type, self::REFRESH_EVENTS, true)) {
            $this->mark($id, 'ignored');

            return response()->json(['ok' => true, 'ignored' => true], 202);
        }

        // Respond first, then pull (never keep the Hub waiting; refresh is locked + idempotent).
        $done = false;
        app()->terminating(function () use ($entitlements, $id, &$done) {
            if ($done) {
                return; // terminate callbacks can fire again on long-lived workers
            }
            $done = true;

            try {
                $result = $entitlements->refresh(true);
                $this->mark($id, $result['ok'] || $result['error'] === 'not_connected' ? 'processed' : 'failed', $result['error'] ?? null);
            } catch (\Throwable $e) {
                $this->mark($id, 'failed', substr($e->getMessage(), 0, 200));
            }
        });

        return response()->json(['ok' => true], 202);
    }

    public static function validSignature(string $secret, string $id, string $ts, string $body, string $header): bool
    {
        $keys = [$secret];
        $raw = preg_replace('/^whsec_/', '', $secret);
        $decoded = base64_decode($raw, true);
        if ($decoded !== false && $decoded !== '') {
            $keys[] = $decoded;
        }

        foreach ($keys as $key) {
            $mac = base64_encode(hash_hmac('sha256', $id.'.'.$ts.'.'.$body, $key, true));
            foreach (preg_split('/\s+/', trim($header)) as $candidate) {
                if (strpos($candidate, 'v1,') === 0 && hash_equals($mac, substr($candidate, 3))) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function mark(string $id, string $status, ?string $error = null): void
    {
        try {
            DB::table('webhook_inbox')->where('provider', 'marketplace')->where('event_id', substr($id, 0, 128))->update([
                'status' => $status, 'error' => $error, 'processed_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
        }
    }
}
