<?php

namespace Crater\Support\Modules;

use Crater\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Installation-level marketplace state, kept in the global `settings` table (not exposed through the
 * generic settings API — see UpdateSettingsController/GetSettingsController, which refuse these keys).
 */
class MarketplaceSettings
{
    public const RESERVED = [
        'api_token',
        'marketplace_installation_id',
        'marketplace_install_token',
        'marketplace_install_secret',
        'marketplace_registered_at',
        'marketplace_last_ok_at',
        'marketplace_last_checked_at',
        'marketplace_last_error',
        'marketplace_license_token',
        'marketplace_license_ver',
        'marketplace_revoked_jti',
        'marketplace_refresh_after',
        'marketplace_account',
    ];

    /** @var array<string,mixed>|null */
    protected $cache;

    public static function isReserved(string $key): bool
    {
        return in_array($key, self::RESERVED, true) || Str::startsWith($key, 'marketplace_');
    }

    public function get(string $key, $default = null)
    {
        $this->load();

        return array_key_exists($key, $this->cache) ? $this->cache[$key] : $default;
    }

    public function set(string $key, $value): void
    {
        Setting::setSetting($key, $value === null ? '' : (string) $value);
        $this->load();
        $this->cache[$key] = $value === null ? '' : (string) $value;
    }

    public function forget(string $key): void
    {
        Setting::where('option', $key)->delete();
        $this->load();
        unset($this->cache[$key]);
    }

    public function flush(): void
    {
        $this->cache = null;
    }

    // -- typed accessors ------------------------------------------------------------------------

    public function installationId(): ?string
    {
        return $this->get('marketplace_installation_id') ?: null;
    }

    public function ensureInstallationId(): string
    {
        $id = $this->installationId();

        if (! $id) {
            $id = (string) Str::uuid();
            $this->set('marketplace_installation_id', $id);
        }

        return $id;
    }

    public function installToken(): ?string
    {
        return $this->decrypt('marketplace_install_token');
    }

    public function setInstallToken(string $token): void
    {
        $this->set('marketplace_install_token', Crypt::encryptString($token));
    }

    public function installSecret(): ?string
    {
        return $this->decrypt('marketplace_install_secret');
    }

    public function setInstallSecret(string $secret): void
    {
        $this->set('marketplace_install_secret', Crypt::encryptString($secret));
    }

    public function connected(): bool
    {
        return (bool) $this->installToken();
    }

    public function licenseToken(): ?string
    {
        return $this->get('marketplace_license_token') ?: null;
    }

    public function licenseVersion(): int
    {
        return (int) $this->get('marketplace_license_ver', 0);
    }

    /** @return string[] */
    public function revokedJti(): array
    {
        $list = json_decode((string) $this->get('marketplace_revoked_jti', '[]'), true);

        return is_array($list) ? $list : [];
    }

    public function addRevokedJti(array $jtis): void
    {
        $merged = array_values(array_unique(array_merge($this->revokedJti(), array_filter(array_map('strval', $jtis)))));
        $this->set('marketplace_revoked_jti', json_encode(array_slice($merged, -200)));
    }

    public function disconnect(): void
    {
        foreach (['marketplace_install_token', 'marketplace_install_secret', 'marketplace_license_token',
            'marketplace_license_ver', 'marketplace_registered_at', 'marketplace_last_ok_at',
            'marketplace_last_checked_at', 'marketplace_last_error', 'marketplace_refresh_after',
            'marketplace_account', 'marketplace_revoked_jti', 'api_token'] as $key) {
            $this->forget($key);
        }
    }

    // -------------------------------------------------------------------------------------------

    protected function decrypt(string $key): ?string
    {
        $raw = $this->get($key);

        if (! $raw) {
            return null;
        }

        try {
            return Crypt::decryptString($raw);
        } catch (\Throwable $e) {
            return null; // APP_KEY rotated or value corrupted → treated as not connected
        }
    }

    protected function load(): void
    {
        if ($this->cache !== null) {
            return;
        }

        $this->cache = [];

        try {
            $this->cache = Setting::where('option', 'like', 'marketplace\_%')
                ->orWhere('option', 'api_token')
                ->pluck('value', 'option')
                ->all();
        } catch (\Throwable $e) {
            $this->cache = [];
        }
    }
}
