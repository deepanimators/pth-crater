<?php

namespace Crater\Services\ServiceApi;

use Crater\Models\ServiceApiKey;
use InvalidArgumentException;

/**
 * Creates, parses and verifies service API keys.
 *
 *   tbk_live_<prefix>_<secret>   prefix = 8 chars [a-z0-9] (public id), secret = 32 random bytes base64url
 *
 * Only sha256(secret) is persisted. The plain key is returned once by create()/rotate().
 */
class KeyManager
{
    public const TOKEN_PREFIX = 'tbk_live_';

    /**
     * @param  string[]  $scopes
     * @return array{key:ServiceApiKey,token:string}
     */
    public function create(int $companyId, string $name, array $scopes, ?\DateTimeInterface $expiresAt = null, ?int $createdBy = null, ?int $rotatedFrom = null): array
    {
        $scopes = $this->normaliseScopes($scopes);

        if (! \DB::table('companies')->where('id', $companyId)->exists()) {
            throw new InvalidArgumentException("Company {$companyId} does not exist.");
        }

        for ($i = 0; $i < 5; $i++) {
            $prefix = $this->randomPrefix();
            if (! ServiceApiKey::where('key_prefix', $prefix)->exists()) {
                break;
            }
        }

        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $key = ServiceApiKey::create([
            'company_id' => $companyId,
            'name' => $name,
            'key_prefix' => $prefix,
            'key_hash' => hash('sha256', $secret),
            'scopes' => $scopes,
            'created_by' => $createdBy,
            'expires_at' => $expiresAt,
            'rotated_from_id' => $rotatedFrom,
        ]);

        ServiceUser::forCompany($companyId); // identity + pivot row are created once, here, not on every request

        return ['key' => $key, 'token' => self::TOKEN_PREFIX.$prefix.'_'.$secret];
    }

    /** Issues a new key with the same company, name and scopes; the old key stays valid until revoked (overlap). */
    public function rotate(ServiceApiKey $old, ?\DateTimeInterface $expiresAt = null, ?int $createdBy = null): array
    {
        if ($old->isRevoked()) {
            throw new InvalidArgumentException('The key is already revoked.');
        }

        return $this->create((int) $old->company_id, $old->name, (array) $old->scopes, $expiresAt, $createdBy, (int) $old->id);
    }

    public function revoke(ServiceApiKey $key): void
    {
        if (! $key->isRevoked()) {
            $key->update(['revoked_at' => now()]);
        }
    }

    /** @return array{prefix:string,secret:string}|null */
    public static function parse(?string $token): ?array
    {
        if (! $token || strncmp($token, self::TOKEN_PREFIX, strlen(self::TOKEN_PREFIX)) !== 0) {
            return null;
        }

        $rest = substr($token, strlen(self::TOKEN_PREFIX));
        if (! preg_match('/^([a-z0-9]{8})_([A-Za-z0-9_-]{32,128})$/', $rest, $m)) {
            return null;
        }

        return ['prefix' => $m[1], 'secret' => $m[2]];
    }

    /** Constant-time check of a secret against the stored hash. */
    public static function matches(ServiceApiKey $key, string $secret): bool
    {
        return hash_equals((string) $key->key_hash, hash('sha256', $secret));
    }

    /** @param  string[]  $scopes */
    public function normaliseScopes(array $scopes): array
    {
        $scopes = array_values(array_unique(array_map('trim', $scopes)));
        $allowed = config('service_api.scopes');
        $bad = array_diff($scopes, $allowed);

        if (! $scopes || $bad) {
            throw new InvalidArgumentException('Scopes must be a non-empty subset of: '.implode(', ', $allowed).($bad ? ' (unknown: '.implode(', ', $bad).')' : ''));
        }

        return $scopes;
    }

    protected function randomPrefix(): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $out = '';
        for ($i = 0; $i < 8; $i++) {
            $out .= $alphabet[random_int(0, 35)];
        }

        return $out;
    }
}
