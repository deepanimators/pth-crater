<?php

namespace Crater\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * C5 — `Idempotency-Key` for create endpoints (POST /invoices, /payments, /customers, /expenses).
 *
 *  - no header                      -> pass through untouched
 *  - first request with a key       -> executes; a 2xx answer is stored for 24 h
 *  - same key + same request        -> the stored answer is replayed (`Idempotent-Replayed: true`), nothing re-executes
 *  - same key + different request   -> 422 idempotency_key_reused
 *  - same key while still running   -> 409 idempotency_in_progress (+ Retry-After)
 *  - non-2xx / 5xx answers          -> not stored, the key is released so the client may retry
 *
 * Scope = user + company + key, so keys never collide across tenants. If the table is not migrated
 * yet the middleware is inert (never breaks a create).
 */
class IdempotencyKey
{
    public const PATHS = [
        'api/v1/invoices', 'api/v1/estimates', 'api/v1/payments', 'api/v1/customers', 'api/v1/expenses',
        // Hub <-> Book service API (contract: every POST is idempotent)
        'api/v1/service/invoices', 'api/v1/service/invoices/*/payments', 'api/v1/service/credit-notes',
    ];

    protected const STALE_AFTER = 60;     // seconds a 'processing' row blocks others
    protected const TTL = 86400;          // seconds a completed answer is replayed
    protected const MAX_BODY = 1000000;   // bytes of response we are willing to store

    public function handle(Request $request, Closure $next)
    {
        $key = $request->header('Idempotency-Key');

        if ($key === null || $key === '' || ! $request->isMethod('POST') || ! $request->is(...self::PATHS)) {
            return $next($request);
        }

        if (! preg_match('/^[A-Za-z0-9_\-:.]{8,100}$/', $key)) {
            return response()->json(['success' => false, 'error' => 'invalid_idempotency_key',
                'message' => 'Idempotency-Key must be 8-100 characters of A-Z a-z 0-9 _ - : .'], 422);
        }

        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        $company = (int) $request->header('company');
        $keyHash = hash('sha256', $user->id.'|'.$company.'|'.$key);
        $requestHash = hash('sha256', $request->method().'|'.$request->path().'|'.$request->getContent());
        $now = time();

        try {
            $outcome = $this->acquire($keyHash, $requestHash, $user->id, $company, $request, $now);
        } catch (\Throwable $e) {
            return $next($request); // table missing / DB hiccup: never block a create
        }

        if ($outcome instanceof \Symfony\Component\HttpFoundation\Response) {
            return $outcome;
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $this->release($keyHash);
            throw $e;
        }

        $this->finish($keyHash, $response, $now);

        return $response;
    }

    /** @return true|\Symfony\Component\HttpFoundation\Response true = we own the key and must execute */
    protected function acquire(string $keyHash, string $requestHash, int $userId, int $company, Request $request, int $now)
    {
        $table = DB::table('idempotency_keys');
        $stamp = date('Y-m-d H:i:s', $now);

        try {
            $table->insert([
                'key_hash' => $keyHash, 'request_hash' => $requestHash, 'user_id' => $userId,
                'company_id' => $company ?: null, 'method' => 'POST', 'path' => substr($request->path(), 0, 191),
                'state' => 'processing', 'locked_at' => $stamp, 'expires_at' => date('Y-m-d H:i:s', $now + self::TTL),
                'created_at' => $stamp, 'updated_at' => $stamp,
            ]);

            return true;
        } catch (\Illuminate\Database\QueryException $e) {
            // duplicate key => somebody used this key before; anything else (no table) is rethrown below
        }

        $row = DB::table('idempotency_keys')->where('key_hash', $keyHash)->first();
        if (! $row) {
            throw new \RuntimeException('idempotency store unavailable');
        }

        if (! hash_equals($row->request_hash, $requestHash)) {
            return response()->json(['success' => false, 'error' => 'idempotency_key_reused',
                'message' => 'This Idempotency-Key was already used with a different request.'], 422);
        }

        $expired = $row->expires_at && strtotime($row->expires_at) < $now;

        if ($row->state === 'completed' && ! $expired) {
            return response((string) $row->response_body, (int) $row->status_code)
                ->header('Content-Type', $row->content_type ?: 'application/json')
                ->header('Idempotent-Replayed', 'true');
        }

        $lockedAt = $row->locked_at ? strtotime($row->locked_at) : 0;
        if ($row->state === 'processing' && ! $expired && $lockedAt > $now - self::STALE_AFTER) {
            return response()->json(['success' => false, 'error' => 'idempotency_in_progress',
                'message' => 'A request with this Idempotency-Key is still being processed.'], 409)->header('Retry-After', '2');
        }

        // stale/expired row: take it over atomically (only one caller wins the UPDATE)
        $won = DB::table('idempotency_keys')->where('key_hash', $keyHash)->where('updated_at', $row->updated_at)->update([
            'state' => 'processing', 'locked_at' => $stamp, 'expires_at' => date('Y-m-d H:i:s', $now + self::TTL),
            'status_code' => null, 'response_body' => null, 'completed_at' => null, 'updated_at' => $stamp,
        ]);

        if (! $won) {
            return response()->json(['success' => false, 'error' => 'idempotency_in_progress',
                'message' => 'A request with this Idempotency-Key is still being processed.'], 409)->header('Retry-After', '2');
        }

        return true;
    }

    protected function finish(string $keyHash, $response, int $now): void
    {
        try {
            $status = method_exists($response, 'getStatusCode') ? $response->getStatusCode() : 200;
            $body = method_exists($response, 'getContent') ? (string) $response->getContent() : '';

            if ($status < 200 || $status >= 300 || strlen($body) > self::MAX_BODY) {
                $this->release($keyHash);

                return;
            }

            $stamp = date('Y-m-d H:i:s', $now);
            DB::table('idempotency_keys')->where('key_hash', $keyHash)->update([
                'state' => 'completed', 'status_code' => $status, 'response_body' => $body,
                'content_type' => substr((string) $response->headers->get('Content-Type', 'application/json'), 0, 100),
                'completed_at' => $stamp, 'updated_at' => $stamp,
            ]);
        } catch (\Throwable $e) {
            $this->release($keyHash);
        }
    }

    protected function release(string $keyHash): void
    {
        try {
            DB::table('idempotency_keys')->where('key_hash', $keyHash)->where('state', 'processing')->delete();
        } catch (\Throwable $e) {
        }
    }
}
