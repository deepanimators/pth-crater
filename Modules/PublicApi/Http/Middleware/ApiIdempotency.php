<?php

namespace Modules\PublicApi\Http\Middleware;

use Closure;
use Crater\Http\Middleware\IdempotencyKey;
use Illuminate\Http\Request;
use Modules\PublicApi\Support\ApiException;
use Modules\PublicApi\Support\ErrorEnvelope;
use Symfony\Component\HttpFoundation\Response;

/**
 * `Idempotency-Key` for every mutating public API call (POST/PUT/PATCH/DELETE). Same engine and table
 * (`idempotency_keys`) as the internal API, but scoped to the API KEY instead of a user, and answering with the
 * public error envelope. A completed 2xx answer is replayed for 24 h with `Idempotent-Replayed: true`;
 * the same key with a different body is 422 `idempotency_key_reused`; a concurrent duplicate is 409.
 */
class ApiIdempotency extends IdempotencyKey
{
    public function handle(Request $request, Closure $next)
    {
        $key = $request->header('Idempotency-Key');

        if ($key === null || $key === '' || $request->isMethod('GET') || $request->isMethod('HEAD')) {
            return $next($request);
        }

        if (! preg_match('/^[A-Za-z0-9_\-:.]{8,100}$/', $key)) {
            throw new ApiException(422, 'invalid_idempotency_key', 'Idempotency-Key must be 8-100 characters of A-Z a-z 0-9 _ - : .');
        }

        $apiKey = $request->attributes->get('api_key');
        if (! $apiKey) {
            return $next($request);
        }

        $company = (int) $apiKey->company_id;
        $keyHash = hash('sha256', 'public-api|'.$apiKey->id.'|'.$company.'|'.$key);
        $requestHash = hash('sha256', $request->method().'|'.$request->path().'|'.$request->getContent());
        $now = time();

        try {
            $outcome = $this->acquire($keyHash, $requestHash, 0, $company, $request, $now);
        } catch (\Throwable $e) {
            return $next($request); // store unavailable: never block a write
        }

        if ($outcome instanceof Response) {
            if ($outcome->getStatusCode() >= 400) {
                $data = json_decode((string) $outcome->getContent(), true) ?: [];
                $headers = $outcome->headers->has('Retry-After') ? ['Retry-After' => $outcome->headers->get('Retry-After')] : [];

                return ErrorEnvelope::make($request, $outcome->getStatusCode(), (string) ($data['error'] ?? 'idempotency_error'), (string) ($data['message'] ?? ''), [], $headers);
            }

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
}
