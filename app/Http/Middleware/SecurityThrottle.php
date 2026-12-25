<?php

namespace Crater\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Crater\Support\ThrottleStore;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * A11 / A5: per-route-class throttles (login 5/min, pdf+report 20/min, import 10/min; see config/security.php)
 * plus progressive lockout for repeated failed logins (per email+IP, exponential back-off, auto-reset on success).
 * Global middleware, matched by path so no route file has to change.
 */
class SecurityThrottle
{
    public function handle(Request $request, Closure $next)
    {
        $path = trim($request->path(), '/');
        foreach (config('security.throttles', []) as $name => $cfg) {
            if (! Str::is($cfg['paths'], $path)) {
                continue;
            }
            [$max, $decay] = $cfg['limit'];
            $isLogin = $name === 'login';
            if ($isLogin && ! $request->isMethod('POST')) {
                break;
            }
            $identity = $isLogin
                ? sha1(strtolower((string) ($request->input('email', $request->input('username', '')))).'|'.$request->ip())
                : 'ip:'.$request->ip(); // global middleware runs before StartSession, so never touch the user/session here
            $key = "sec:{$name}:{$identity}";

            if ($isLogin && ($retry = $this->lockedFor($identity))) {
                return $this->deny($request, $retry);
            }
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return $this->deny($request, RateLimiter::availableIn($key));
            }
            RateLimiter::hit($key, $decay * 60);

            $response = $next($request);
            if ($isLogin) {
                $response->getStatusCode() >= 400 ? $this->fail($identity) : ThrottleStore::cache()->forget("sec:fail:{$identity}");
            }

            return $response;
        }

        return $next($request);
    }

    private function lockedFor(string $identity): int
    {
        $until = (int) ThrottleStore::cache()->get("sec:lock:{$identity}", 0);

        return max(0, $until - time());
    }

    private function fail(string $identity): void
    {
        $cfg = config('security.login_lockout');
        $free = (int) $cfg['free_attempts'];
        $n = (int) ThrottleStore::cache()->get("sec:fail:{$identity}", 0) + 1;
        ThrottleStore::cache()->put("sec:fail:{$identity}", $n, now()->addMinutes($cfg['window_minutes']));
        if ($n >= $free) {
            $minutes = min((int) $cfg['max_minutes'], (int) $cfg['base_minutes'] * (2 ** intdiv($n - $free, 1)));
            ThrottleStore::cache()->put("sec:lock:{$identity}", time() + $minutes * 60, now()->addMinutes($minutes));
        }
    }

    private function deny(Request $request, int $retryAfter)
    {
        $body = ['message' => 'Too many attempts. Try again later.', 'retry_after' => $retryAfter];

        return response()->json($body, 429, ['Retry-After' => max(1, $retryAfter)]);
    }
}
