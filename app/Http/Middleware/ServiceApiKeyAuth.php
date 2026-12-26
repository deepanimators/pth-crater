<?php

namespace Crater\Http\Middleware;

use Closure;
use Crater\Models\ServiceApiKey;
use Crater\Services\ServiceApi\KeyManager;
use Crater\Services\ServiceApi\ServiceUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * `service-key:<scope>` — authenticates a Hub/service call.
 *
 *  - Authorization: Bearer tbk_live_<prefix>_<secret>; sha256(secret) compared in constant time (a dummy compare runs
 *    for unknown prefixes so timing does not reveal which prefixes exist)
 *  - revoked / expired / scope missing are hard errors; the key's company is authoritative:
 *    a `company` header that differs is 403 company_mismatch (never a silent fallback)
 *  - runs as the company's non-login service user; no Sanctum token is created
 *  - per-key rate limit (default 120/min) and a failure limiter (per prefix+ip, plus a per-IP ceiling) that only gates invalid keys
 *  - every POST must carry a valid Idempotency-Key (replay itself is handled by the `idempotent` middleware)
 *  - audits every call (key id, route, status, idempotency key, external_ref) — never bodies
 */
class ServiceApiKeyAuth
{
    public function handle(Request $request, Closure $next, string $scope = '')
    {
        $started = microtime(true);
        $ip = (string) $request->ip();

        $parsed = KeyManager::parse($request->bearerToken());
        $key = $parsed ? ServiceApiKey::where('key_prefix', $parsed['prefix'])->first() : null;

        if (! $parsed || ! $key || ! KeyManager::matches($key, $parsed['secret'])) {
            if (! $parsed || ! $key) {
                hash_equals(hash('sha256', 'dummy'), hash('sha256', (string) ($parsed['secret'] ?? 'x'))); // constant-ish work
            }

            // The failure limiter only ever gates INVALID credentials, so a valid caller can never be locked out by
            // someone else's noise (even behind the same NAT IP). Per (prefix, ip) with a generous per-IP ceiling.
            // NB: RateLimiter uses the default cache store; production needs a shared one (CACHE_DRIVER=database/redis),
            // with `array`/per-lambda `file` the counters are per instance only (see docs/integrations/hub-billing.md).
            $pairKey = 'svc-auth-fail:'.$ip.':'.($parsed['prefix'] ?? '-');
            $ipKey = 'svc-auth-fail-ip:'.$ip;
            if (RateLimiter::tooManyAttempts($pairKey, (int) config('service_api.auth_fail_limit'))
                || RateLimiter::tooManyAttempts($ipKey, (int) config('service_api.auth_fail_ip_limit'))) {
                return $this->reject($request, null, null, 429, 'too_many_attempts', 'Too many failed attempts.', $started, RateLimiter::availableIn($pairKey));
            }
            RateLimiter::hit($pairKey, 60);
            RateLimiter::hit($ipKey, 60);

            return $this->reject($request, $key, $key ? $key->key_prefix : null, 401, 'invalid_key', 'The API key is missing or invalid.', $started);
        }

        if ($key->isRevoked()) {
            return $this->reject($request, $key, $key->key_prefix, 401, 'key_revoked', 'This API key was revoked.', $started);
        }

        if ($key->isExpired()) {
            return $this->reject($request, $key, $key->key_prefix, 401, 'key_expired', 'This API key has expired.', $started);
        }

        if ($scope !== '' && ! $key->hasScope($scope)) {
            return $this->reject($request, $key, $key->key_prefix, 403, 'scope_missing', 'This API key lacks the scope '.$scope.'.', $started);
        }

        $header = $request->header('company');
        if ($header !== null && $header !== '' && (string) $header !== (string) $key->company_id) {
            return $this->reject($request, $key, $key->key_prefix, 403, 'company_mismatch', 'The company header does not match the company of this API key.', $started);
        }

        if ($request->isMethod('POST') && ! preg_match('/^[A-Za-z0-9_:-]{8,100}$/', (string) $request->header('Idempotency-Key'))) {
            return $this->reject($request, $key, $key->key_prefix, 422, 'idempotency_key_required', 'POST requires an Idempotency-Key header (8-100 characters of A-Z a-z 0-9 _ : -).', $started);
        }

        $limiterKey = 'svc-key:'.$key->id;
        $max = (int) config('service_api.rate_limit');
        if (RateLimiter::tooManyAttempts($limiterKey, $max)) {
            return $this->reject($request, $key, $key->key_prefix, 429, 'rate_limited', 'Rate limit exceeded.', $started, RateLimiter::availableIn($limiterKey));
        }
        RateLimiter::hit($limiterKey, 60);

        // the company is pinned from the key; a client supplied `format` could override the number format, drop it
        $request->headers->set('company', (string) $key->company_id);
        $request->query->remove('format');
        $request->request->remove('format');

        $user = ServiceUser::forCompany((int) $key->company_id);
        $request->setUserResolver(function () use ($user) {
            return $user;
        });
        auth()->setUser($user);
        $request->attributes->set('service_key', $key);

        $this->touch($key, $ip);

        $response = $next($request);

        $this->audit($request, $key, $key->key_prefix, $response, $started);

        return $response;
    }

    protected function reject(Request $request, ?ServiceApiKey $key, ?string $prefix, int $status, string $code, string $message, float $started, ?int $retryAfter = null)
    {
        $response = response()->json(['error' => $code, 'message' => $message], $status);
        if ($retryAfter) {
            $response->header('Retry-After', (string) max(1, $retryAfter));
        }

        // Unauthenticated noise must not grow the table: failures are audited only for a prefix that matches an existing key,
        // never for 429s from the failure limiter, and at most once a minute per (code, prefix). Retention: `book:api-audit:prune`.
        if ($key && $code !== 'too_many_attempts'
            && RateLimiter::attempt('svc-audit:'.$code.':'.$key->id, 1, function () {
            }, 60)) {
            $this->audit($request, $key, $prefix, $response, $started);
        }

        return $response;
    }

    /** last_used_* at most once a minute so a busy integration does not write on every call */
    protected function touch(ServiceApiKey $key, string $ip): void
    {
        try {
            if (! $key->last_used_at || $key->last_used_at->lt(now()->subMinute()) || $key->last_used_ip !== $ip) {
                DB::table('service_api_keys')->where('id', $key->id)->update(['last_used_at' => now(), 'last_used_ip' => substr($ip, 0, 45)]);
            }
        } catch (\Throwable $e) {
            // never block a call because bookkeeping failed
        }
    }

    protected function audit(Request $request, ?ServiceApiKey $key, ?string $prefix, $response, float $started): void
    {
        try {
            $error = null;
            $status = $response->getStatusCode();
            if ($status >= 400) {
                $body = json_decode((string) $response->getContent(), true);
                $error = is_array($body) && isset($body['error']) && is_string($body['error']) ? substr($body['error'], 0, 60) : null;
            }

            $ref = $request->route('external_ref') ?: $request->input('external_ref');

            DB::table('service_api_audit')->insert([
                'key_id' => $key ? $key->id : null,
                'company_id' => $key ? $key->company_id : null,
                'key_prefix' => $prefix === null ? null : substr($prefix, 0, 16),
                'method' => substr($request->method(), 0, 10),
                'route' => substr('/'.ltrim($request->path(), '/'), 0, 191),
                'status' => $status,
                'error_code' => $error,
                'idempotency_key' => $request->header('Idempotency-Key') ? substr((string) $request->header('Idempotency-Key'), 0, 100) : null,
                'external_ref' => is_string($ref) ? substr($ref, 0, 120) : null,
                'tax_rounding_adjust' => (int) $request->attributes->get('tax_rounding_adjust', 0),
                'ip' => substr((string) $request->ip(), 0, 45),
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // the audit write must never block or fail a request
        }
    }
}
