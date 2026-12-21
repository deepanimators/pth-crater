<?php

namespace Crater\Console\Commands;

use Crater\Models\ServiceApiKey;
use Illuminate\Console\Command;

/** php artisan book:api-key:list [--company=ID] — never prints secrets or hashes. */
class ServiceApiKeyList extends Command
{
    protected $signature = 'book:api-key:list {--company= : only this company id}';

    protected $description = 'List service API keys (prefix, scopes, last use, state)';

    public function handle()
    {
        $rows = ServiceApiKey::query()->when($this->option('company'), function ($q) {
            $q->where('company_id', (int) $this->option('company'));
        })->orderBy('id')->get()->map(function (ServiceApiKey $k) {
            return [
                $k->id, $k->key_prefix, $k->company_id, $k->name, implode(',', (array) $k->scopes),
                $k->isRevoked() ? 'revoked' : ($k->isExpired() ? 'expired' : 'active'),
                $k->expires_at ? $k->expires_at->toDateTimeString() : '-',
                $k->last_used_at ? $k->last_used_at->toDateTimeString() : '-',
                $k->rotated_from_id ?: '-',
            ];
        });

        $this->table(['id', 'prefix', 'company', 'name', 'scopes', 'state', 'expires', 'last used', 'rotated from'], $rows->all());
        $this->line('Service API is '.(config('service_api.enabled') ? 'ENABLED' : 'DISABLED (SERVICE_API_KEYS_ENABLED=false: routes return 404)').'.');

        return 0;
    }
}
