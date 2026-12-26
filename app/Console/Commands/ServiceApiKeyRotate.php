<?php

namespace Crater\Console\Commands;

use Crater\Models\ServiceApiKey;
use Crater\Services\ServiceApi\KeyManager;
use Illuminate\Console\Command;

/**
 * php artisan book:api-key:rotate {id|prefix} [--revoke-old]
 * Issues a NEW key (same company, name, scopes) and keeps the old one valid so the Hub can switch without downtime;
 * revoke the old key afterwards (book:api-key:revoke), or pass --revoke-old to cut over immediately.
 */
class ServiceApiKeyRotate extends Command
{
    protected $signature = 'book:api-key:rotate {key : key id or 8-character prefix} {--days= : expire the new key after N days} {--revoke-old : revoke the old key right away}';

    protected $description = 'Rotate a service API key (new secret shown once; old key stays valid for the overlap unless --revoke-old)';

    public function handle(KeyManager $keys)
    {
        $old = ServiceApiKey::where(ctype_digit($this->argument('key')) ? 'id' : 'key_prefix', $this->argument('key'))->first();
        if (! $old) {
            $this->error('No such key.');

            return 1;
        }

        try {
            $result = $keys->rotate($old, $this->option('days') ? now()->addDays((int) $this->option('days')) : null);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return 1;
        }

        if ($this->option('revoke-old')) {
            $keys->revoke($old);
        }

        $new = $result['key'];
        $this->info("New key #{$new->id} ({$new->key_prefix}) replaces #{$old->id} ({$old->key_prefix}); the old key is ".($this->option('revoke-old') ? 'revoked.' : 'still valid until you revoke it.'));
        $this->warn('Copy the key now. It is not stored and cannot be shown again:');
        $this->line($result['token']);

        return 0;
    }
}
