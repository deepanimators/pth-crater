<?php

namespace Modules\GstCompliance\Gsp;

use Crater\Support\Modules\HubCredentialClient;
use Illuminate\Http\Client\ConnectionException;

/**
 * Runs one GSP operation for a company: loads the credentials, makes sure there is a valid token (cached encrypted, refreshed
 * before expiry, refreshed once more on an `auth` error) and retries transient / rate-limit failures inline with backoff.
 * Business-level retry across requests is the outbox's job; idempotency keys make a retried generate call safe.
 */
class GspGateway
{
    private $store;
    private $manager;
    /** @var callable function(int $milliseconds): void */
    private $sleeper;
    /** @var callable|null returns unix time (tests) */
    public $clock;

    public function __construct(CredentialStore $store, GspManager $manager, ?callable $sleeper = null)
    {
        $this->store = $store;
        $this->manager = $manager;
        $this->sleeper = $sleeper ?: function (int $ms) {
            usleep($ms * 1000);
        };
    }

    /**
     * @param  callable  $op  function(GspClient $client, GspSession $session): array
     */
    public function call(int $companyId, string $gstin, callable $op): array
    {
        // Hub-managed credentials first (MARKETPLACE_CREDENTIALS_ENABLED); else the per-company row.
        $creds = $this->hubCredentials($companyId, $gstin) ?: $this->store->credentials($companyId, $gstin);
        if (! $creds) {
            throw new GspException(GspException::PERMANENT, 'No GSP credentials are configured for GSTIN '.$gstin.'.');
        }

        $client = $this->manager->client($creds->provider);
        $retries = (int) config('gst_compliance.inline_retries', 2);
        $backoff = (array) config('gst_compliance.inline_backoff_ms', [300, 1200]);
        $attempt = 0;
        $refreshed = false;
        $force = false;

        while (true) {
            try {
                $session = $this->session($creds, $client, $force);

                return $op($client, $session);
            } catch (ConnectionException $e) {
                $e = new GspException(GspException::TRANSIENT, 'Network error talking to the GSP.');
                if ($attempt >= $retries) {
                    throw $e;
                }
            } catch (GspException $e) {
                if ($e->kind === GspException::AUTH && ! $refreshed) {
                    $refreshed = true;
                    $force = true;
                    continue;
                }
                if (! $e->retryable() || $attempt >= $retries) {
                    throw $e;
                }
            }

            $ms = isset($e->retryAfter) && $e->retryAfter ? min(5000, $e->retryAfter * 1000) : (int) ($backoff[min($attempt, count($backoff) - 1)] ?? 500);
            ($this->sleeper)($ms);
            $attempt++;
        }
    }

    public function hubCredentials(int $companyId, string $gstin): ?GspCredentials
    {
        $hub = app(HubCredentialClient::class);
        if (! $hub->enabled() || ! $hub->proxyUrl('gsp') || ! ($token = $hub->token('e-invoicing', $companyId, ['irn', 'eway']))) {
            return null;
        }

        return new GspCredentials($companyId, $gstin, 'hub', false, ['service_token' => $token]);
    }

    public function session(GspCredentials $creds, GspClient $client, bool $forceRefresh = false): GspSession
    {
        if ($creds->provider === 'hub') {
            // Short-lived service token minted by the hub: no local token cache, no vendor login.
            return new GspSession($creds, new GspToken((string) $creds->secret('service_token'), time() + 120));
        }

        $skew = (int) config('gst_compliance.token_skew_seconds', 120);
        $token = $forceRefresh ? null : $this->store->token($creds->companyId, $creds->gstin);

        if (! $token || ! $token->validFor($skew, $this->clock ? (int) call_user_func($this->clock) : null)) {
            $token = $client->authenticate($creds);
            $this->store->saveToken($creds->companyId, $creds->gstin, $token);
        }

        return new GspSession($creds, $token);
    }
}
