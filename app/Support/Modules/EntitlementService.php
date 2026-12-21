<?php

namespace Crater\Support\Modules;

use Crater\Models\Company;
use Crater\Models\CompanyModule;
use Crater\Models\LicenceEvent;
use Crater\Models\ModuleLicense;
use Crater\Support\RequestMemo;
use Illuminate\Support\Facades\Cache;

/**
 * Decides what each company may use. Truth sources, strongest first:
 *   1. grandfathered company ids (env MARKETPLACE_GRANDFATHERED_COMPANY_IDS, default 1,2) — permanent,
 *      independent of the marketplace being reachable;
 *   2. the stored marketplace licence token, RE-VERIFIED (signature, iss/aud/sub) on every process
 *      start — editing the DB cannot unlock anything;
 *   3. manual rows from `modules:grant-local`, only if MODULES_ALLOW_LOCAL_GRANTS is on.
 *
 * Phases: active|trial → grace (past exp, full function + banner) → expired (read-only, or hidden).
 */
class EntitlementService
{
    protected $settings;
    protected $client;
    protected $verifier;
    protected $registry;

    /** @var array|false|null verified claims of the stored token (false = none/invalid) */
    protected $claims;

    public function __construct(MarketplaceSettings $settings, MarketplaceClient $client, LicenseVerifier $verifier, ModuleRegistry $registry)
    {
        $this->settings = $settings;
        $this->client = $client;
        $this->verifier = $verifier;
        $this->registry = $registry;
    }

    public function settings(): MarketplaceSettings
    {
        return $this->settings;
    }

    public function registry(): ModuleRegistry
    {
        return $this->registry;
    }

    public function connected(): bool
    {
        return $this->settings->connected();
    }

    // -- company handle (opaque id sent to the marketplace) -----------------------------------------

    public function companyHandle(int $companyId): string
    {
        return 'c_'.substr(hash('sha256', ($this->settings->installationId() ?? '').':'.$companyId), 0, 8);
    }

    public function isGrandfathered(?int $companyId): bool
    {
        return $companyId !== null && in_array($companyId, (array) config('marketplace.grandfathered_company_ids', []), true);
    }

    // -- verified token ---------------------------------------------------------------------------

    /** Claims of the stored licence token if (and only if) it verifies; otherwise null. */
    public function claims(): ?array
    {
        if ($this->claims !== null) {
            return $this->claims ?: null;
        }

        $this->claims = false;
        $token = $this->settings->licenseToken();
        $id = $this->settings->installationId();

        if ($token && $id) {
            try {
                $claims = $this->verifier->verify($token, $id);

                if (! in_array($claims['jti'] ?? '', $this->settings->revokedJti(), true)) {
                    $this->claims = $claims;
                }
            } catch (LicenceException $e) {
                LicenceEvent::record('verify_fail', null, ['reason' => $e->reason]);
            }
        }

        return $this->claims ?: null;
    }

    public function forgetMemo(): void
    {
        $this->claims = null;
        $this->settings->flush();
        $store = app()->bound('request_memo') ? app('request_memo') : null;
        if ($store) {
            foreach (array_keys($store->getArrayCopy()) as $key) {
                if (strpos((string) $key, 'module_') === 0) {
                    $store->offsetUnset($key);
                }
            }
        }
    }

    // -- state -------------------------------------------------------------------------------------

    /**
     * @return array{slug:string,name:?string,version:?string,installed:bool,entitled:bool,enabled:bool,status:string,
     *   reason:?string,allowed:bool,writable:bool,read_only:bool,source:?string,plan:?string,limits:array,
     *   expires_at:?string,grace_until:?string,depends_on:array,on_disable:string,export_always:bool,buy_url:string}
     */
    public function state(string $slug, ?int $companyId): array
    {
        return RequestMemo::remember('module_state.'.$slug.'.'.($companyId ?? 0), function () use ($slug, $companyId) {
            return $this->computeState($slug, $companyId);
        });
    }

    public function states(?int $companyId): array
    {
        $out = [];
        foreach ($this->registry->all() as $slug => $manifest) {
            $out[$slug] = $this->state($slug, $companyId);
        }

        return $out;
    }

    protected function computeState(string $slug, ?int $companyId): array
    {
        $manifest = $this->registry->get($slug);

        $state = [
            'slug' => $slug,
            'name' => $manifest['name'] ?? null,
            'version' => $manifest['version'] ?? null,
            'installed' => (bool) $manifest,
            'entitled' => false,
            'enabled' => false,
            'status' => 'locked',
            'reason' => 'not_entitled',
            'allowed' => false,
            'writable' => false,
            'read_only' => false,
            'source' => null,
            'plan' => null,
            'limits' => [],
            'expires_at' => null,
            'grace_until' => null,
            'depends_on' => $manifest['depends_on'] ?? [],
            'on_disable' => $manifest['on_disable'] ?? 'readonly',
            'export_always' => (bool) ($manifest['export_always'] ?? false),
            'buy_url' => $this->client->buyUrl($slug),
        ];

        if (! $manifest) {
            return array_merge($state, ['status' => 'not_installed', 'reason' => 'not_installed']);
        }

        $ent = $this->entitlementFor($slug, $companyId);

        if (! $ent) {
            return $state;
        }

        $state['entitled'] = true;
        $state['source'] = $ent['source'];
        $state['plan'] = $ent['plan'];
        $state['limits'] = $ent['limits'];
        $state['expires_at'] = $ent['exp'] ? date('c', $ent['exp']) : null;
        $state['grace_until'] = $ent['grace_until'] ? date('c', $ent['grace_until']) : null;

        if ($ent['phase'] === 'suspended') {
            return array_merge($state, ['entitled' => false, 'status' => 'suspended', 'reason' => 'suspended']);
        }

        $state['enabled'] = $this->companyEnabled($slug, $companyId, $ent['source'] === 'grandfathered');

        if (! $state['enabled']) {
            return array_merge($state, ['status' => 'disabled', 'reason' => 'not_enabled']);
        }

        foreach ($manifest['depends_on'] as $dep) {
            if (! $this->state($dep, $companyId)['allowed']) {
                return array_merge($state, ['status' => 'locked', 'reason' => 'dependency_missing']);
            }
        }

        $state['reason'] = null;

        switch ($ent['phase']) {
            case 'active':
                $state['status'] = $ent['status'] === 'trial' ? 'trial' : 'active';
                $state['allowed'] = $state['writable'] = true;
                break;
            case 'grace':
                $state['status'] = 'grace';
                $state['allowed'] = $state['writable'] = true;
                break;
            default: // expired
                $state['status'] = 'expired';
                $state['reason'] = 'expired';
                $state['read_only'] = $manifest['on_disable'] === 'readonly';
                $state['allowed'] = $state['read_only'];
        }

        return $state;
    }

    /** @return array{status:string,phase:string,source:string,plan:?string,limits:array,exp:?int,grace_until:?int}|null */
    protected function entitlementFor(string $slug, ?int $companyId): ?array
    {
        if ($this->isGrandfathered($companyId)) {
            return ['status' => 'active', 'phase' => 'active', 'source' => 'grandfathered', 'plan' => 'grandfathered',
                'limits' => [], 'exp' => null, 'grace_until' => null];
        }

        $best = null;
        $rank = ['active' => 0, 'grace' => 1, 'expired' => 2, 'suspended' => 3];
        $consider = function (?array $candidate) use (&$best, $rank) {
            if ($candidate && ($best === null || $rank[$candidate['phase']] < $rank[$best['phase']])) {
                $best = $candidate;
            }
        };

        if ($claims = $this->claims()) {
            $tokenPhase = $this->verifier->phase($claims);
            $handle = $companyId ? $this->companyHandle($companyId) : null;

            foreach ($claims['ent'] as $ent) {
                if (($ent['m'] ?? null) !== $slug) {
                    continue;
                }

                $cmp = (array) ($ent['cmp'] ?? ['*']);
                if (! in_array('*', $cmp, true) && ($handle === null || ! in_array($handle, $cmp, true))) {
                    continue;
                }

                $consider($this->fromClaim($ent, $claims, $tokenPhase));
            }
        }

        if (config('marketplace.allow_local_grants')) {
            $consider($this->fromManualRow($slug));
        }

        return $best;
    }

    protected function fromClaim(array $ent, array $claims, string $tokenPhase): array
    {
        $st = (string) ($ent['st'] ?? 'active');
        $source = (string) ($ent['src'] ?? 'marketplace');
        $exp = isset($ent['exp']) && $ent['exp'] !== null ? (int) $ent['exp'] : null;
        $graceDays = (int) ($claims['grace_days'] ?? config('marketplace.default_grace_days', 14));
        $skew = (int) config('marketplace.clock_skew', 300);
        $now = time();

        // Perpetual grandfathered entitlements do not depend on the freshness of the token.
        $perpetual = $source === 'grandfathered' && $exp === null;

        if (in_array($st, ['suspended', 'revoked'], true)) {
            $phase = 'suspended';
        } elseif ($perpetual) {
            $phase = 'active';
        } else {
            $entPhase = $exp === null ? 'active' : ($now <= $exp + $skew ? 'active' : ($now <= $exp + $graceDays * 86400 ? 'grace' : 'expired'));
            $rank = ['active' => 0, 'grace' => 1, 'expired' => 2];
            $phase = $rank[$entPhase] >= $rank[$tokenPhase] ? $entPhase : $tokenPhase;
        }

        $graceUntil = null;
        if ($phase === 'grace') {
            $graceUntil = $tokenPhase === 'grace' ? $this->verifier->graceUntil($claims) : ($exp ? $exp + $graceDays * 86400 : null);
        }

        return [
            'status' => $st,
            'phase' => $phase,
            'source' => $source,
            'plan' => $ent['plan'] ?? null,
            'limits' => (array) ($ent['lim'] ?? []),
            'exp' => $exp,
            'grace_until' => $graceUntil,
        ];
    }

    protected function fromManualRow(string $slug): ?array
    {
        try {
            $row = ModuleLicense::where('slug', $slug)->where('source', 'manual')->first();
        } catch (\Throwable $e) {
            return null; // table not migrated yet
        }

        if (! $row || in_array($row->status, ['suspended', 'revoked', 'expired'], true)) {
            return null;
        }

        $exp = $row->expires_at ? $row->expires_at->getTimestamp() : null;

        if ($exp !== null && time() > $exp) {
            return null;
        }

        return ['status' => $row->status, 'phase' => 'active', 'source' => 'manual', 'plan' => $row->plan,
            'limits' => (array) $row->limits, 'exp' => $exp, 'grace_until' => null];
    }

    protected function companyEnabled(string $slug, ?int $companyId, bool $defaultOn): bool
    {
        if (! $companyId) {
            return false;
        }

        $rows = RequestMemo::remember('module_company_rows.'.$companyId, function () use ($companyId) {
            try {
                return CompanyModule::where('company_id', $companyId)->pluck('enabled', 'slug')->all();
            } catch (\Throwable $e) {
                return []; // table not migrated yet → only grandfathered defaults apply
            }
        });

        if (array_key_exists($slug, $rows)) {
            return (bool) $rows[$slug];
        }

        return $defaultOn;
    }

    /** Enabled companies of a module (for limits.companies). */
    public function enabledCompanyCount(string $slug): int
    {
        try {
            return CompanyModule::where('slug', $slug)->where('enabled', true)->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    // -- connect / refresh ------------------------------------------------------------------------

    /** @return array{ok:bool,error:?string,message:?string,account:?array} */
    public function connect(string $token): array
    {
        $token = trim($token);

        if (strlen($token) < 16 || strlen($token) > 512 || preg_match('/\s/', $token)) {
            return ['ok' => false, 'error' => 'invalid_token', 'message' => null, 'account' => null];
        }

        $ping = $this->client->ping($token);

        if (! $ping['ok']) {
            return ['ok' => false, 'error' => $ping['error'] ?? 'invalid_token', 'message' => $ping['message'] ?? null, 'account' => null];
        }

        $installationId = $this->settings->ensureInstallationId();

        $this->settings->setInstallToken($token);

        $register = $this->client->register($this->registrationPayload($installationId));

        if (! $register['ok']) {
            $this->settings->disconnect();
            LicenceEvent::record('connect_fail', null, ['error' => $register['error']]);

            return ['ok' => false, 'error' => $register['error'] ?? 'upstream_error', 'message' => $register['message'] ?? null, 'account' => null];
        }

        if (! empty($register['data']['install_secret'])) {
            $this->settings->setInstallSecret((string) $register['data']['install_secret']);
        }

        $account = $ping['data']['account'] ?? null;
        $this->settings->forget('api_token'); // legacy plaintext token from the stock UI
        $this->settings->set('marketplace_registered_at', now()->toIso8601String());
        $this->settings->set('marketplace_account', json_encode($account));
        LicenceEvent::record('connected', null, ['account' => $account['id'] ?? null]);

        $this->refresh(true);

        return ['ok' => true, 'error' => null, 'message' => null, 'account' => $account];
    }

    public function disconnect(): void
    {
        $this->settings->disconnect();
        $this->forgetMemo();
        LicenceEvent::record('disconnected');

        try {
            ModuleLicense::whereIn('source', ['marketplace', 'grandfathered'])->delete();
        } catch (\Throwable $e) {
            // table not migrated yet
        }
    }

    /** @return array{ok:bool,error:?string,changed:bool} never throws */
    public function refresh(bool $force = false): array
    {
        if (! $this->connected()) {
            return ['ok' => false, 'error' => 'not_connected', 'changed' => false];
        }

        $lock = null;
        try {
            $lock = Cache::lock('modules:refresh', 30);
            if (! $lock->get()) {
                return ['ok' => false, 'error' => 'refresh_in_progress', 'changed' => false];
            }
        } catch (\Throwable $e) {
            $lock = null;
        }

        try {
            return $this->doRefresh();
        } finally {
            if ($lock) {
                try {
                    $lock->release();
                } catch (\Throwable $e) {
                }
            }
        }
    }

    protected function doRefresh(): array
    {
        $id = $this->settings->ensureInstallationId();
        $this->settings->set('marketplace_last_checked_at', now()->toIso8601String());

        $handles = [];
        foreach (Company::pluck('id') as $companyId) {
            $handles[] = $this->companyHandle((int) $companyId);
        }

        $response = $this->client->entitlements(array_filter([
            'installation_id' => $id,
            'since_version' => $this->settings->licenseVersion() ?: null,
            'companies' => implode(',', $handles),
        ]));

        if ($response['status'] === 304) {
            $this->settings->set('marketplace_last_ok_at', now()->toIso8601String());
            $this->settings->set('marketplace_last_error', '');

            return ['ok' => true, 'error' => null, 'changed' => false];
        }

        if (! $response['ok']) {
            $this->settings->set('marketplace_last_error', (string) ($response['error'] ?? 'refresh_failed'));
            LicenceEvent::record('refresh_fail', null, ['error' => $response['error'], 'status' => $response['status']]);

            return ['ok' => false, 'error' => $response['error'], 'changed' => false];
        }

        $token = (string) ($response['data']['token'] ?? '');

        try {
            $claims = $this->verifier->verify($token, $id);
        } catch (LicenceException $e) {
            $this->settings->set('marketplace_last_error', 'verify_failed:'.$e->reason);
            LicenceEvent::record('verify_fail', null, ['reason' => $e->reason]);

            return ['ok' => false, 'error' => 'verify_failed:'.$e->reason, 'changed' => false];
        }

        // Anti-rollback: an older entitlement_version can't replace a newer one.
        if ((int) ($claims['ver'] ?? 0) < $this->settings->licenseVersion()) {
            $this->settings->set('marketplace_last_error', 'rollback_rejected');
            LicenceEvent::record('verify_fail', null, ['reason' => 'rollback_rejected', 'ver' => $claims['ver'] ?? null]);

            return ['ok' => false, 'error' => 'rollback_rejected', 'changed' => false];
        }

        $revoked = array_merge((array) ($claims['rev'] ?? []), array_map(function ($r) {
            return $r['jti'] ?? null;
        }, (array) ($response['data']['revocations'] ?? [])));
        $this->settings->addRevokedJti($revoked);

        if (in_array($claims['jti'] ?? '', $this->settings->revokedJti(), true)) {
            $this->settings->set('marketplace_last_error', 'revoked');
            LicenceEvent::record('revoked', null, ['jti' => $claims['jti'] ?? null]);

            return ['ok' => false, 'error' => 'revoked', 'changed' => false];
        }

        $changed = $token !== $this->settings->licenseToken();

        $this->settings->set('marketplace_license_token', $token);
        $this->settings->set('marketplace_license_ver', (int) ($claims['ver'] ?? 0));
        $this->settings->set('marketplace_last_ok_at', now()->toIso8601String());
        $this->settings->set('marketplace_last_error', '');

        $base = (int) ($claims['refresh_after'] ?? 0) > time()
            ? (int) $claims['refresh_after'] - time()
            : (int) config('marketplace.default_refresh_after', 21600);
        $jitter = (float) config('marketplace.refresh_jitter', 0.2);
        $delay = (int) round($base * (1 + (mt_rand(-100, 100) / 100) * $jitter));
        $this->settings->set('marketplace_refresh_after', time() + max(300, $delay));

        $this->syncRows($claims);
        $this->forgetMemo();

        LicenceEvent::record('refresh_ok', null, ['ver' => $claims['ver'] ?? null, 'modules' => count($claims['ent']), 'kid' => $claims['_kid'] ?? null]);

        return ['ok' => true, 'error' => null, 'changed' => $changed];
    }

    /**
     * Store an ALREADY VERIFIED licence token exactly like a successful marketplace refresh would
     * (used by `modules:test-licence --store`; callers must verify the token first).
     */
    public function acceptToken(string $token, array $claims): void
    {
        $this->settings->set('marketplace_license_token', $token);
        $this->settings->set('marketplace_license_ver', (int) ($claims['ver'] ?? 0));
        $this->settings->set('marketplace_last_ok_at', now()->toIso8601String());
        $this->settings->set('marketplace_last_error', '');
        $this->settings->set('marketplace_refresh_after', time() + max(300, (int) config('marketplace.default_refresh_after', 21600)));

        $this->syncRows($claims);
        $this->forgetMemo();

        LicenceEvent::record('refresh_ok', null, ['ver' => $claims['ver'] ?? null, 'modules' => count($claims['ent']), 'kid' => $claims['_kid'] ?? null, 'test' => true]);
    }

    /** Mirror the verified claims into module_licenses (UI/reporting only; the gate re-verifies the token). */
    protected function syncRows(array $claims): void
    {
        try {
            $seen = [];
            foreach ($claims['ent'] as $ent) {
                $slug = $ent['m'] ?? null;
                if (! $slug) {
                    continue;
                }
                $seen[] = $slug;
                $exp = isset($ent['exp']) && $ent['exp'] !== null ? (int) $ent['exp'] : null;

                ModuleLicense::updateOrCreate(['slug' => $slug], [
                    'status' => (string) ($ent['st'] ?? 'active'),
                    'plan' => $ent['plan'] ?? null,
                    'source' => (string) ($ent['src'] ?? 'marketplace'),
                    'scope' => 'company',
                    'limits' => $ent['lim'] ?? [],
                    'company_handles' => $ent['cmp'] ?? ['*'],
                    'starts_at' => isset($claims['nbf']) ? date('Y-m-d H:i:s', (int) $claims['nbf']) : null,
                    'expires_at' => $exp ? date('Y-m-d H:i:s', $exp) : null,
                    'grace_until' => $exp ? date('Y-m-d H:i:s', $exp + (int) ($claims['grace_days'] ?? 14) * 86400) : null,
                    'token_kid' => $claims['_kid'] ?? null,
                    'token_jti' => $claims['jti'] ?? null,
                    'payload' => $ent,
                    'verified_at' => now(),
                    'last_checked_at' => now(),
                ]);
            }

            ModuleLicense::whereIn('source', ['marketplace', 'grandfathered'])->whereNotIn('slug', $seen)->delete();
        } catch (\Throwable $e) {
            // table not migrated yet — gate still works from the verified token
        }
    }

    /** Refresh after the response when the soft TTL has passed (never blocks users). */
    public function refreshIfStale(): void
    {
        try {
            if (! $this->connected()) {
                return;
            }

            $after = (int) $this->settings->get('marketplace_refresh_after', 0);

            if ($after === 0 || time() >= $after) {
                $this->refresh();
            }
        } catch (\Throwable $e) {
            // best effort
        }
    }

    public function registrationPayload(string $installationId): array
    {
        $bundled = [];
        foreach ($this->registry->all() as $slug => $m) {
            $bundled[] = ['slug' => $slug, 'version' => $m['version']];
        }

        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: request()->getHost();

        return [
            'installation_id' => $installationId,
            'domain' => $host,
            'platform_version' => (string) config('marketplace.platform_version'),
            'php_version' => PHP_VERSION,
            'company_count' => (int) Company::count(),
            'modules_bundled' => $bundled,
            'environment' => app()->environment(),
        ];
    }

    /** Status block for the UI / CLI. */
    public function summary(): array
    {
        $claims = $this->claims();
        $phase = $claims ? $this->verifier->phase($claims) : null;
        $account = json_decode((string) $this->settings->get('marketplace_account', ''), true);

        return [
            'connected' => $this->connected(),
            'marketplace_url' => config('marketplace.url'),
            'installation_id' => $this->settings->installationId(),
            'account' => is_array($account) ? $account : null,
            'licence_phase' => $phase,
            'licence_version' => $this->settings->licenseVersion() ?: null,
            'account_id' => $claims['_acct'] ?? null,
            'seats_purchased' => $claims['_seats'] ?? null,
            'licence_expires_at' => $claims ? date('c', (int) $claims['exp']) : null,
            'grace_until' => $claims && $phase === 'grace' ? date('c', $this->verifier->graceUntil($claims)) : null,
            'last_checked_at' => $this->settings->get('marketplace_last_checked_at') ?: null,
            'last_ok_at' => $this->settings->get('marketplace_last_ok_at') ?: null,
            'last_error' => $this->settings->get('marketplace_last_error') ?: null,
            'keys_configured' => count((array) config('marketplace.keys')) > 0,
        ];
    }
}
