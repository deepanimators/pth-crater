<?php

namespace Modules\PublicApi\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\PublicApi\Support\Scopes;

/**
 * Per-company API key. The secret is never stored: only sha256(token) and a lookup prefix.
 * Token format: tbk_<8 char prefix>_<40 char secret>.
 */
class ApiKey extends Model
{
    protected $table = 'public_api_keys';

    protected $guarded = [];

    protected $hidden = ['key_hash'];

    protected $casts = ['expires_at' => 'datetime', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];

    public const TOKEN_PATTERN = '/^tbk_([A-Za-z0-9]{8})_([A-Za-z0-9]{40})$/';

    /** @return array{0:string,1:string} [plaintext token, prefix] — the caller must show the token once and drop it. */
    public static function generateToken(): array
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $pick = function (int $n) use ($alphabet) {
            $out = '';
            for ($i = 0; $i < $n; $i++) {
                $out .= $alphabet[random_int(0, 61)];
            }

            return $out;
        };
        $prefix = $pick(8);

        return ['tbk_'.$prefix.'_'.$pick(40), $prefix];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function scopeList(): array
    {
        $list = json_decode((string) $this->scopes, true);

        return is_array($list) ? $list : [];
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopeList(), true);
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function toManagementArray(): array
    {
        return [
            'id' => (int) $this->id,
            'name' => $this->name,
            'prefix' => $this->prefix,
            'scopes' => $this->scopeList(),
            'rate_limit_per_minute' => (int) $this->rate_limit_per_minute,
            'expires_at' => optional($this->expires_at)->toIso8601String(),
            'last_used_at' => optional($this->last_used_at)->toIso8601String(),
            'revoked_at' => optional($this->revoked_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'status' => $this->revoked_at ? 'revoked' : (($this->expires_at && $this->expires_at->isPast()) ? 'expired' : 'active'),
        ];
    }

    public static function validScopes(): array
    {
        return Scopes::all();
    }
}
