<?php

namespace Crater\Services\Accounting;

use Crater\Support\Modules\HubCredentialClient;
use Illuminate\Support\Facades\Http;

/**
 * Thin Plaid API client. Everything is inert (configured() === false) until PLAID_CLIENT_ID and
 * PLAID_SECRET are set; controllers answer 501 in that case.
 *
 * Env: PLAID_CLIENT_ID, PLAID_SECRET, PLAID_ENV (sandbox|development|production, default sandbox),
 *      PLAID_COUNTRY_CODES (default US,GB,CA - Plaid does not cover Indian banks), PLAID_WEBHOOK_URL (optional).
 */
class PlaidClient
{
    /** Hub-managed bank_feed [proxy url, token] for the current company, or null (env credentials are used). */
    protected function hub(): ?array
    {
        $hub = app(HubCredentialClient::class);
        $company = (int) request()->header('company');
        if (! $hub->enabled() || $company < 1 || ! ($url = $hub->proxyUrl('plaid')) || ! ($token = $hub->token('banking', $company, ['bank_feed']))) {
            return null;
        }

        return [$url, $token];
    }

    /** True when the bank feed is served through the TUC Now hub (status only, no secret). */
    public function managedByHub(): bool
    {
        return $this->hub() !== null;
    }

    public function configured(): bool
    {
        return $this->hub() !== null || (string) config('services.plaid.client_id') !== '' && (string) config('services.plaid.secret') !== '';
    }

    public function linkToken(string $clientUserId): array
    {
        $payload = [
            'client_name' => config('app.name', 'TUC Book'),
            'language' => 'en',
            'country_codes' => config('services.plaid.country_codes'),
            'user' => ['client_user_id' => $clientUserId],
            'products' => ['transactions'],
        ];
        if (config('services.plaid.webhook')) {
            $payload['webhook'] = config('services.plaid.webhook');
        }

        return $this->post('/link/token/create', $payload);
    }

    public function exchange(string $publicToken): array
    {
        return $this->post('/item/public_token/exchange', ['public_token' => $publicToken]);
    }

    public function accounts(string $accessToken): array
    {
        return $this->post('/accounts/get', ['access_token' => $accessToken]);
    }

    public function sync(string $accessToken, ?string $cursor): array
    {
        $payload = ['access_token' => $accessToken, 'count' => 250];
        if ($cursor) {
            $payload['cursor'] = $cursor;
        }

        return $this->post('/transactions/sync', $payload);
    }

    protected function post(string $path, array $payload): array
    {
        if ($hub = $this->hub()) {
            $response = Http::withToken($hub[1])->timeout(25)->acceptJson()->withoutRedirecting()->post($hub[0].$path, $payload);
            if ($response->failed()) {
                throw new LedgerException('Plaid error: '.($response->json('error_message') ?: $response->status()));
            }

            return $response->json();
        }

        $response = Http::timeout(25)->acceptJson()->post($this->baseUrl().$path, $payload + [
            'client_id' => config('services.plaid.client_id'),
            'secret' => config('services.plaid.secret'),
        ]);

        if ($response->failed()) {
            throw new LedgerException('Plaid error: '.($response->json('error_message') ?: $response->status()));
        }

        return $response->json();
    }

    protected function baseUrl(): string
    {
        switch (config('services.plaid.env')) {
            case 'production':
                return 'https://production.plaid.com';
            case 'development':
                return 'https://development.plaid.com';
            default:
                return 'https://sandbox.plaid.com';
        }
    }
}
