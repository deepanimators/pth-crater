<?php

namespace Modules\PublicApi\Http\Middleware;

use Closure;
use Crater\Models\Company;
use Crater\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Modules\PublicApi\Models\ApiKey;
use Modules\PublicApi\Support\ApiException;
use Modules\PublicApi\Support\ErrorEnvelope;

/**
 * Authenticates `Authorization: Bearer tbk_...` (or `X-Api-Key`) and pins the request to the key's company:
 *  - lookup by the 8 char prefix, then constant-time compare of sha256(token) (the secret is never stored)
 *  - sets the `company` header so every existing company-scoped helper sees ONLY the key's tenant
 *  - acts as the user who created the key (falls back to the company owner) for creator_id fields
 *  - per-key rate limit (fixed 60 s window) with X-RateLimit-* headers
 */
class AuthenticateApiKey
{
    public function handle(Request $request, Closure $next)
    {
        ErrorEnvelope::requestId($request);

        $token = $request->bearerToken() ?: $request->header('X-Api-Key');
        $key = $this->resolve((string) $token);

        if (! $key) {
            throw new ApiException(401, 'invalid_api_key', 'The API key is missing or invalid.', [], ['WWW-Authenticate' => 'Bearer']);
        }

        if ($key->revoked_at !== null) {
            throw new ApiException(401, 'api_key_revoked', 'This API key has been revoked.');
        }

        if ($key->expires_at !== null && $key->expires_at->isPast()) {
            throw new ApiException(401, 'api_key_expired', 'This API key has expired.');
        }

        $company = Company::find($key->company_id);
        if (! $company) {
            throw new ApiException(401, 'invalid_api_key', 'The API key is missing or invalid.');
        }

        $limit = max(1, (int) $key->rate_limit_per_minute);
        $bucket = 'public-api:'.$key->id;
        if (RateLimiter::tooManyAttempts($bucket, $limit)) {
            $retry = max(1, RateLimiter::availableIn($bucket));
            throw new ApiException(429, 'rate_limited', 'Rate limit exceeded for this API key.', [], [
                'Retry-After' => $retry, 'X-RateLimit-Limit' => $limit, 'X-RateLimit-Remaining' => 0,
            ]);
        }
        RateLimiter::hit($bucket, 60);

        $this->touch($key, $request);

        // pin tenant + acting user
        $request->headers->set('company', (string) $key->company_id);
        $user = $this->actingUser($key, $company);
        if ($user) {
            $request->setUserResolver(function () use ($user) {
                return $user;
            });
            Auth::setUser($user);
        }
        $request->attributes->set('api_key', $key);
        $request->attributes->set('api_company_id', (int) $key->company_id);

        $response = $next($request);

        $response->headers->set('X-Request-Id', ErrorEnvelope::requestId($request));
        $response->headers->set('X-RateLimit-Limit', (string) $limit);
        $response->headers->set('X-RateLimit-Remaining', (string) max(0, $limit - RateLimiter::attempts($bucket)));

        return $response;
    }

    protected function resolve(string $token): ?ApiKey
    {
        if (! preg_match(ApiKey::TOKEN_PATTERN, $token, $m)) {
            return null;
        }

        $key = ApiKey::where('prefix', $m[1])->first();

        return $key && hash_equals((string) $key->key_hash, ApiKey::hashToken($token)) ? $key : null;
    }

    /** last_used_at is written at most once a minute per key (no write per request). */
    protected function touch(ApiKey $key, Request $request): void
    {
        try {
            if ($key->last_used_at === null || $key->last_used_at->lt(now()->subMinute())) {
                DB::table('public_api_keys')->where('id', $key->id)->update([
                    'last_used_at' => now(), 'last_used_ip' => substr((string) $request->ip(), 0, 45),
                ]);
            }
        } catch (\Throwable $e) {
            // bookkeeping must never fail a request
        }
    }

    protected function actingUser(ApiKey $key, Company $company): ?User
    {
        $user = $key->created_by ? User::find($key->created_by) : null;

        if ($user && $user->hasCompany($company->id)) {
            return $user;
        }

        return $company->owner_id ? User::find($company->owner_id) : null;
    }
}
