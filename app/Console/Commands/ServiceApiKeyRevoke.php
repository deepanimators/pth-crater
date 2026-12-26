<?php

namespace Crater\Console\Commands;

use Crater\Models\ServiceApiKey;
use Crater\Services\ServiceApi\KeyManager;
use Illuminate\Console\Command;

/** php artisan book:api-key:revoke {id|prefix} — soft revoke (row kept for the audit trail). */
class ServiceApiKeyRevoke extends Command
{
    protected $signature = 'book:api-key:revoke {key : key id or 8-character prefix}';

    protected $description = 'Revoke a service API key immediately';

    public function handle(KeyManager $keys)
    {
        $key = ServiceApiKey::where(ctype_digit($this->argument('key')) ? 'id' : 'key_prefix', $this->argument('key'))->first();
        if (! $key) {
            $this->error('No such key.');

            return 1;
        }

        $keys->revoke($key);
        $this->info("Key #{$key->id} ({$key->key_prefix}) revoked.");

        return 0;
    }
}
