<?php

namespace Crater\Support\Modules;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Fetches short-lived hub service tokens (see MarketplaceClient::serviceToken) used instead of locally stored vendor secrets.
 * Never throws and never blocks a request for long: returns null when the feature is off, the installation is not
 * registered, the module is not licensed (402) or the hub is unreachable; callers then fall back to the per-company row / env.
 * The token is cached encrypted (Crypt) until expires_at - 30 s, is never logged and never sent to the frontend.
 * Disabled unless MARKETPLACE_CREDENTIALS_ENABLED=true. Razorpay stays per-company: those are the customer's own merchant keys.
 */
class HubCredentialClient
{
    protected $client;
    protected $entitlements;

    public function __construct(MarketplaceClient $client, EntitlementService $entitlements)
    {
        $this->client = $client;
        $this->entitlements = $entitlements;
    }

    public function enabled(): bool
    {
        return (bool) config('marketplace.credentials.enabled');
    }

    /** https proxy URL for `ai` | `gsp` | `plaid` (http only in local/testing), or null when unset/insecure. */
    public function proxyUrl(string $kind): ?string
    {
        $url = rtrim((string) config('marketplace.credentials.proxy.'.$kind), '/');
        if ($url === '') {
            return null;
        }
        if (stripos($url, 'https://') !== 0 && ! app()->environment('local', 'testing')) {
            return null;
        }

        return $url;
    }

    /** True when a token can be had (for the "managed by TUC Now" status; never reveals the token). */
    public function available(string $module, ?int $companyId, array $scope): bool
    {
        return $this->token($module, $companyId, $scope) !== null;
    }

    public function token(string $module, ?int $companyId, array $scope): ?string
    {
        if (! $this->enabled() || ! $companyId) {
            return null;
        }

        sort($scope);
        $key = 'hubcred:'.sha1($companyId.'|'.$module.'|'.implode(',', $scope));

        try {
            if (Cache::has($key.':neg')) {
                return null;
            }
            if (($cached = Cache::get($key)) !== null) {
                return Crypt::decryptString($cached);
            }

            $ttl = (int) config('marketplace.credentials.token_ttl', 120);
            $res = $this->client->serviceToken($module, $this->entitlements->companyHandle($companyId), $scope, $ttl);
            $token = $res['data']['token'] ?? null;

            if (! $res['ok'] || ! is_string($token) || $token === '') {
                // 402 module_not_licensed / not_connected / hub down: remember briefly so we do not hammer the hub.
                $neg = (int) config('marketplace.credentials.negative_ttl', 60);
                Cache::put($key.':neg', 1, $res['status'] === 402 ? max($neg, 300) : $neg);

                return null;
            }

            $expires = strtotime((string) ($res['data']['expires_at'] ?? '')) ?: (time() + $ttl);
            $life = $expires - time() - 30;
            if ($life > 0) {
                Cache::put($key, Crypt::encryptString($token), $life);
            }

            app(UsageReporter::class)->record($module, 'credential_token', 1, $companyId, ['scope' => implode(',', $scope)]);

            return $token;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
