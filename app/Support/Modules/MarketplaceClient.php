<?php

namespace Crater\Support\Modules;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Thin HTTP client for the tucnow.in marketplace API (docs/modules/03-marketplace-api-spec.md).
 *
 * Security: base URL comes from config only (never user input), HTTPS + TLS verification are
 * mandatory (local-dev escape hatch aside), redirects are never followed (SSRF / open-redirect),
 * private/loopback IP literals are refused, every request has short timeouts and bounded retries.
 * Every method returns a normalised array and NEVER throws on network failure:
 *   ['ok' => bool, 'status' => int, 'data' => array, 'error' => string|null, 'headers' => array]
 */
class MarketplaceClient
{
    /** @var MarketplaceSettings */
    protected $settings;

    /** @var string */
    protected $base;

    public function __construct(MarketplaceSettings $settings)
    {
        $this->settings = $settings;
        $this->base = (string) config('marketplace.url');
    }

    public function baseUrl(): string
    {
        return $this->base.rtrim((string) config('marketplace.api_prefix', '/api/v1'), '/');
    }

    /** Public link to buy a module on the marketplace site. */
    public function buyUrl(string $slug): string
    {
        $query = http_build_query(array_filter([
            'installation' => $this->settings->installationId(),
            // where the marketplace sends the buyer back after checkout (the 402 card shows a success banner)
            'return_url' => self::returnUrl($slug),
        ]));

        return $this->base.'/catalog/'.rawurlencode($slug).($query ? '?'.$query : '');
    }

    /** Same-origin return URL after a purchase; built from APP_URL only (never from request input). */
    public static function returnUrl(string $slug): ?string
    {
        $app = rtrim((string) config('app.url'), '/');

        return $app === '' ? null : $app.'/admin/modules/'.rawurlencode($slug).'?checkout=success';
    }

    public function validateTarget(): ?string
    {
        $parts = parse_url($this->base);
        $host = $parts['host'] ?? null;
        $scheme = $parts['scheme'] ?? null;
        $insecureOk = (bool) config('marketplace.allow_insecure') && app()->environment(['local', 'testing']);

        if (! $host || ! in_array($scheme, ['https', 'http'], true)) {
            return 'invalid_marketplace_url';
        }

        if ($scheme !== 'https' && ! $insecureOk) {
            return 'marketplace_requires_https';
        }

        if (! $insecureOk && filter_var($host, FILTER_VALIDATE_IP)
            && ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return 'marketplace_host_not_allowed';
        }

        if (! $insecureOk && in_array(strtolower($host), ['localhost', '0.0.0.0'], true)) {
            return 'marketplace_host_not_allowed';
        }

        return null;
    }

    public function ping(?string $tokenOverride = null): array
    {
        return $this->request('GET', '/ping', [], $tokenOverride);
    }

    public function register(array $payload, ?string $tokenOverride = null): array
    {
        return $this->request('POST', '/installations/register', $payload, $tokenOverride, true);
    }

    public function heartbeat(array $payload): array
    {
        return $this->request('POST', '/installations/heartbeat', $payload, null, true);
    }

    public function catalogue(array $query = []): array
    {
        return $this->request('GET', '/modules', $query);
    }

    public function module(string $slug): array
    {
        return $this->request('GET', '/modules/'.rawurlencode($slug));
    }

    public function entitlements(array $query = []): array
    {
        return $this->request('GET', '/entitlements', $query);
    }

    public function revocations(?string $since = null): array
    {
        return $this->request('GET', '/entitlements/revocations', array_filter(['since' => $since]));
    }

    /** Latest published release of a product (e.g. tuc-book, tuc-book-mobile). */
    public function latestRelease(string $product, array $query = []): array
    {
        return $this->request('GET', '/products/'.rawurlencode($product).'/releases/latest', $query);
    }

    /** Metering batch; the idempotency key is stable per batch so a retry can never double count. */
    public function usage(array $events, string $idempotencyKey): array
    {
        return $this->request('POST', '/usage', ['events' => $events], null, true, $idempotencyKey);
    }

    /** Public JWKS (no token needed). Same TLS / no-redirect / timeout rules as every other call. */
    public function jwks(string $url): array
    {
        $parts = parse_url($url);
        $base = parse_url($this->base);

        // JWKS must come from the marketplace host itself, over https (unless local dev escape hatch).
        if ($this->validateTarget() !== null || ($parts['host'] ?? null) !== ($base['host'] ?? '')
            || (($parts['scheme'] ?? '') !== 'https' && ! (bool) config('marketplace.allow_insecure'))) {
            return $this->failure(0, 'jwks_url_not_allowed');
        }

        try {
            $cfg = (array) config('marketplace.http');
            $response = Http::withOptions(['verify' => true, 'allow_redirects' => false, 'connect_timeout' => $cfg['connect_timeout'] ?? 3])
                ->timeout($cfg['timeout'] ?? 8)->acceptJson()->get($url);
        } catch (\Throwable $e) {
            return $this->failure(0, 'network_error', $e->getMessage());
        }

        $json = $response->json();

        return ['ok' => $response->successful() && is_array($json), 'status' => $response->status(),
            'data' => is_array($json) ? $json : [], 'error' => $response->successful() ? null : 'upstream_error', 'headers' => $response->headers()];
    }

    /**
     * Short-lived service token (POST /service-tokens, aud svc:<module>) for out-of-process features.
     * `$company` is the hub company handle (c_xxxxxxxx), never the numeric id. TTL is clamped to 30..300 s.
     */
    public function serviceToken(string $module, ?string $company, array $scope, int $ttl = 120): array
    {
        return $this->request('POST', '/service-tokens', array_filter([
            'module' => $module,
            'company' => $company,
            'scope' => array_values($scope),
            'ttl' => max(30, min(300, $ttl)),
        ], function ($v) {
            return $v !== null;
        }));
    }

    public function checkout(array $payload): array
    {
        return $this->request('POST', '/checkout', $payload, null, true);
    }

    // -------------------------------------------------------------------------------------------

    protected function request(string $method, string $path, array $data = [], ?string $tokenOverride = null, bool $idempotent = false, ?string $idempotencyKey = null): array
    {
        if ($error = $this->validateTarget()) {
            return $this->failure(0, $error);
        }

        $token = $tokenOverride ?? $this->settings->installToken();

        if (! $token) {
            return $this->failure(0, 'not_connected');
        }

        $url = $this->baseUrl().$path;
        $method = strtoupper($method);
        $isGet = $method === 'GET';
        $query = $isGet && $data ? '?'.http_build_query($data) : '';
        $body = $isGet ? '' : json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $pending = $this->pending($token, $method, $path.$query, $body, $idempotent, $idempotencyKey);
            /** @var Response $response */
            $response = $isGet
                ? $pending->get($url, $data)
                : $pending->withBody($body, 'application/json')->send($method, $url);
        } catch (\Illuminate\Http\Client\RequestException $e) {
            // With retries enabled Laravel throws on any non-2xx; the response still carries the status/body.
            $response = $e->response;
        } catch (\Throwable $e) {
            return $this->failure(0, 'network_error', $e->getMessage());
        }

        $json = $response->json();
        $data = is_array($json) ? $json : [];
        $status = $response->status();

        if ($status >= 200 && $status < 300) {
            return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => null, 'headers' => $response->headers()];
        }

        $code = $data['error']['code'] ?? ($status === 401 ? 'invalid_token' : ($status === 304 ? 'not_modified' : 'upstream_error'));
        $message = $data['error']['message'] ?? null;

        return ['ok' => $status === 304, 'status' => $status, 'data' => $data, 'error' => $code, 'message' => $message, 'headers' => $response->headers()];
    }

    protected function pending(string $token, string $method, string $pathWithQuery, string $body, bool $idempotent, ?string $idempotencyKey = null): PendingRequest
    {
        $cfg = (array) config('marketplace.http');
        $headers = [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer '.$token,
            'X-Platform' => 'tucbook',
            'X-Platform-Version' => (string) config('marketplace.platform_version'),
        ];

        if ($id = $this->settings->installationId()) {
            $headers['X-Installation-Id'] = $id;
        }

        if ($idempotent && $method !== 'GET') {
            $headers['Idempotency-Key'] = $idempotencyKey ?: (string) Str::uuid();
        }

        // Optional request signing (once the marketplace issued an install secret at registration).
        if ($secret = $this->settings->installSecret()) {
            $ts = (string) time();
            $headers['X-Timestamp'] = $ts;
            $headers['X-Signature'] = hash_hmac(
                'sha256',
                $ts."\n".$method."\n".parse_url($this->baseUrl().$pathWithQuery, PHP_URL_PATH).(strpos($pathWithQuery, '?') !== false ? '?'.explode('?', $pathWithQuery, 2)[1] : '')."\n".hash('sha256', $body),
                $secret
            );
        }

        return Http::withHeaders($headers)
            ->withOptions([
                'verify' => true,
                'allow_redirects' => false,
                'connect_timeout' => $cfg['connect_timeout'] ?? 3,
            ])
            ->timeout($cfg['timeout'] ?? 8)
            ->retry(max(1, (int) ($cfg['retries'] ?? 2) + 1), (int) ($cfg['retry_sleep_ms'] ?? 200), function ($exception) {
                // retry connection problems and 5xx, never 4xx
                return $exception instanceof \Illuminate\Http\Client\ConnectionException
                    || ($exception instanceof \Illuminate\Http\Client\RequestException && $exception->response->serverError());
            });
    }

    protected function failure(int $status, string $error, ?string $message = null): array
    {
        return ['ok' => false, 'status' => $status, 'data' => [], 'error' => $error, 'message' => $message, 'headers' => []];
    }
}
