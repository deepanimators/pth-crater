<?php

namespace Crater\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Credential of an integration (Hub). Pinned to ONE company and a fixed scope list; only the sha256 of the
 * secret is stored. Revocation is soft (revoked_at) so the audit trail keeps its key id.
 */
class ServiceApiKey extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['key_hash'];

    protected $casts = [
        'scopes' => 'array',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, (array) $this->scopes, true);
    }
}
