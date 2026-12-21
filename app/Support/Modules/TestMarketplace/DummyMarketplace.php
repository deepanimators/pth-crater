<?php

namespace Crater\Support\Modules\TestMarketplace;

use Crater\Support\Modules\TestKeys;
use Crater\Support\Modules\TestLicenceMinter;

/**
 * A tiny stand-in for https://tucnow.in used ONLY for local testing (`php artisan modules:test-marketplace`).
 * Pure PHP, no framework state: respond() maps a request to [status, headers, body] so it is unit-testable and
 * can run inside PHP's built-in server. Accepts the dummy install token and mints licences with the TEST key.
 */
class DummyMarketplace
{
    /** @var array<string,mixed> */
    protected $cfg;

    public function __construct(array $cfg)
    {
        $this->cfg = array_merge([
            'token' => null,          // exact dummy install token (null = any token starting with tnk_test_)
            'modules' => ['accounting', 'banking', 'purchases', 'audit-log', 'ai-assistant'],   // granted by default
            'status' => 'active',
            'days' => 30,
            'plan' => 'pro',
            'issuer' => 'https://tucnow.in',
            'audience' => 'tucbook-installation',
            'key' => null,            // OpenSSL private key
            'state_file' => sys_get_temp_dir().'/tucnow-test-marketplace-state.json',
            'base' => 'http://127.0.0.1:8899',
            'now' => null,
        ], $cfg);
    }

    /** @return array{0:int,1:array<string,string>,2:string} */
    public function respond(string $method, string $uri, array $headers = [], string $body = ''): array
    {
        $parts = parse_url($uri);
        $path = rtrim($parts['path'] ?? '/', '/') ?: '/';
        parse_str($parts['query'] ?? '', $query);
        $headers = array_change_key_case($headers, CASE_LOWER);
        $method = strtoupper($method);

        // Hosted dummy checkout page (browser, no auth)
        if (preg_match('#^/checkout/(chk_[a-z0-9]+)(/pay)?$#', $path, $m)) {
            return $this->checkoutPage($m[1], ! empty($m[2]));
        }

        if (strpos($path, '/api/v1') !== 0) {
            return $this->json(200, ['name' => 'TUC Now dummy marketplace (testing only)', 'api' => '/api/v1']);
        }

        $route = substr($path, strlen('/api/v1')) ?: '/';

        if (! $this->authorised($headers)) {
            return $this->error(401, 'invalid_token', 'The dummy marketplace only accepts the dummy install token.');
        }

        $installation = (string) ($headers['x-installation-id'] ?? '');

        switch (true) {
            case $method === 'GET' && $route === '/ping':
                return $this->json(200, [
                    'ok' => true,
                    'installation_id' => $installation ?: null,
                    'account' => ['id' => 'acct_test', 'name' => 'Dummy Marketplace (test)'],
                    'server_time' => gmdate('c'),
                ]);

            case $method === 'POST' && $route === '/installations/register':
                $payload = json_decode($body, true) ?: [];

                return $this->json(200, [
                    'installation_id' => $payload['installation_id'] ?? $installation,
                    'status' => 'active',
                    'public_keys' => [],
                    'refresh_after' => 21600,
                ]);

            case $method === 'POST' && $route === '/installations/heartbeat':
                return [204, [], ''];

            case $method === 'GET' && $route === '/modules':
                return $this->json(200, ['data' => array_values($this->catalogue()), 'meta' => ['total' => count($this->catalogue()), 'bundles' => $this->bundles()]]);

            case $method === 'GET' && preg_match('#^/modules/([a-z0-9-]+)$#', $route, $m):
                $cat = $this->catalogue();

                return isset($cat[$m[1]]) ? $this->json(200, ['data' => $cat[$m[1]]] + $cat[$m[1]]) : $this->error(404, 'not_found', 'Unknown module');

            case $method === 'GET' && $route === '/entitlements':
                return $this->entitlements($installation ?: (string) ($query['installation_id'] ?? ''), (string) ($query['companies'] ?? ''), $query);

            case $method === 'GET' && $route === '/entitlements/revocations':
                return $this->json(200, ['data' => []]);

            case $method === 'POST' && $route === '/checkout':
                $payload = json_decode($body, true) ?: [];
                $modules = [];
                foreach ((array) ($payload['items'] ?? []) as $item) {
                    if (! empty($item['module'])) {
                        $modules[] = (string) $item['module'];
                    }
                }
                $id = 'chk_'.bin2hex(random_bytes(5));
                $this->saveState(['checkouts' => [$id => ['modules' => $modules, 'paid' => false]]] + $this->state());

                return $this->json(201, [
                    'checkout_id' => $id,
                    'url' => rtrim($this->cfg['base'], '/').'/checkout/'.$id,
                    'provider' => 'dryrun',
                    'expires_at' => gmdate('c', time() + 3600),
                ]);

            case $method === 'GET' && preg_match('#^/checkout/(chk_[a-z0-9]+)$#', $route, $m):
                $state = $this->state();

                return $this->json(200, ['status' => ! empty($state['checkouts'][$m[1]]['paid']) ? 'paid' : 'pending']);

            case $method === 'GET' && preg_match('#^/products/[a-z0-9-]+/releases/latest$#', $route):
                return $this->error(404, 'not_found', 'No releases in the dummy marketplace');
        }

        return $this->error(404, 'not_found', 'Not implemented in the dummy marketplace');
    }

    protected function authorised(array $headers): bool
    {
        $auth = (string) ($headers['authorization'] ?? '');
        if (stripos($auth, 'Bearer ') !== 0) {
            return false;
        }
        $token = trim(substr($auth, 7));

        if ($this->cfg['token']) {
            return hash_equals((string) $this->cfg['token'], $token);
        }

        return strpos($token, 'tnk_test_') === 0 && strlen($token) >= 16;
    }

    protected function granted(): array
    {
        $state = $this->state();
        $purchased = [];
        foreach ((array) ($state['checkouts'] ?? []) as $c) {
            if (! empty($c['paid'])) {
                $purchased = array_merge($purchased, (array) $c['modules']);
            }
        }

        return array_values(array_unique(array_merge((array) $this->cfg['modules'], $purchased)));
    }

    protected function entitlements(string $installationId, string $companies, array $query): array
    {
        if ($installationId === '' || ! $this->cfg['key']) {
            return $this->error(400, 'validation_failed', 'installation_id and the test private key are required');
        }

        $handles = array_values(array_filter(array_map('trim', explode(',', $companies))));
        $now = $this->cfg['now'] ?? time();

        [$jwt, $claims] = TestLicenceMinter::mint([
            'installation_id' => $installationId,
            'modules' => $this->granted(),
            'companies' => [],   // '*': every company of the installation
            'status' => $this->cfg['status'],
            'days' => $this->cfg['days'],
            'plan' => $this->cfg['plan'],
            'ver' => $now,
            'issuer' => $this->cfg['issuer'],
            'audience' => $this->cfg['audience'],
            'kid' => TestKeys::KID,
            'key' => $this->cfg['key'],
            'now' => $now,
        ]);

        return $this->json(200, [
            'token' => $jwt,
            'expires_at' => gmdate('c', $claims['exp']),
            'refresh_after' => gmdate('c', $claims['refresh_after']),
            'entitlement_version' => $claims['ver'],
            'entitlements' => array_map(function ($e) {
                return ['module' => $e['m'], 'status' => $e['st'], 'plan' => $e['plan'], 'source' => 'marketplace',
                    'expires_at' => gmdate('c', $e['exp']), 'companies' => $e['cmp'], 'limits' => $e['lim']];
            }, $claims['ent']),
            'revocations' => [],
            'messages' => [['level' => 'info', 'text' => 'Dummy marketplace: this licence is signed with a throwaway test key.']],
        ]);
    }

    protected function catalogue(): array
    {
        $defs = [
            'accounting' => ['Accounting', 'finance', 'Double-entry ledger, chart of accounts and financial reports.'],
            'banking' => ['Banking', 'finance', 'Bank accounts, statement import, categorisation and reconciliation.'],
            'purchases' => ['Purchases & Payables', 'finance', 'Vendors, bills and bill payments.'],
            'audit-log' => ['Audit Log', 'compliance', 'Tamper-evident record of every change.'],
            'ai-assistant' => ['AI Assistant', 'ai', 'Receipt extraction, categorisation suggestions and ask-your-books.'],
        ];
        $out = [];
        foreach ($defs as $slug => [$name, $cat, $desc]) {
            $out[$slug] = [
                'slug' => $slug, 'name' => $name, 'category' => $cat, 'status' => 'published',
                'short_description' => $desc, 'long_description' => $desc, 'highlights' => [],
                'cover' => null, 'screenshots' => [], 'video_link' => null,
                'latest_version' => '1.0.0', 'released_at' => '2026-12-01T00:00:00Z',
                'requires_platform' => '^1.0', 'depends_on' => [], 'bundled_since' => '1.0.0',
                'plans' => [
                    ['code' => 'pro', 'name' => 'Pro', 'interval' => 'year', 'price' => ['INR' => 499000, 'USD' => 6000],
                        'limits' => ['companies' => 10, 'users' => 50], 'trial_days' => 14],
                ],
                'bundles' => ['tuc-book-pro'], 'author' => ['name' => 'TUC Now Solutions', 'avatar' => null],
                'license' => 'commercial', 'links' => ['docs' => null, 'changelog' => null],
            ];
        }

        return $out;
    }

    protected function bundles(): array
    {
        return [['slug' => 'tuc-book-pro', 'name' => 'TUC Book Pro', 'includes' => ['accounting', 'banking', 'purchases', 'audit-log'], 'price' => ['INR' => 1499000]]];
    }

    protected function checkoutPage(string $id, bool $pay): array
    {
        $state = $this->state();

        if (empty($state['checkouts'][$id])) {
            return [404, ['Content-Type' => 'text/html; charset=utf-8'], '<h1>Unknown checkout</h1>'];
        }

        if ($pay) {
            $state['checkouts'][$id]['paid'] = true;
            $this->saveState($state);
            $html = '<h1>Dummy payment recorded</h1><p>Modules: '.htmlspecialchars(implode(', ', $state['checkouts'][$id]['modules'])).'</p><p>Go back to TUC Book → Modules and press <b>Refresh</b>.</p>';
        } else {
            $html = '<h1>Dummy checkout (testing only)</h1><p>No real payment. Modules: '.htmlspecialchars(implode(', ', $state['checkouts'][$id]['modules'])).'</p><p><a href="/checkout/'.$id.'/pay">Mark as paid</a></p>';
        }

        return [200, ['Content-Type' => 'text/html; charset=utf-8'], '<!doctype html><meta charset="utf-8"><body style="font-family:sans-serif;max-width:560px;margin:60px auto">'.$html];
    }

    protected function state(): array
    {
        $raw = @file_get_contents($this->cfg['state_file']);
        $data = $raw ? json_decode($raw, true) : null;

        return is_array($data) ? $data : [];
    }

    protected function saveState(array $state): void
    {
        @file_put_contents($this->cfg['state_file'], json_encode($state));
    }

    protected function json(int $status, array $data): array
    {
        return [$status, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], json_encode($data, JSON_UNESCAPED_SLASHES)];
    }

    protected function error(int $status, string $code, string $message): array
    {
        return $this->json($status, ['error' => ['code' => $code, 'message' => $message, 'status' => $status]]);
    }
}
