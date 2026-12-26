<?php

namespace Crater\Console\Commands;

use Crater\Services\ServiceApi\KeyManager;
use Illuminate\Console\Command;

/** php artisan book:api-key:create {company} --name=Hub --scopes=a,b [--days=365]; the secret is printed ONCE. */
class ServiceApiKeyCreate extends Command
{
    protected $signature = 'book:api-key:create {company : company id the key is pinned to} {--name= : label, e.g. "TUC Now Hub"} {--scopes= : comma separated scopes (default: all)} {--days= : expire after N days (default: never)}';

    protected $description = 'Create a service API key for the Hub integration (secret shown once, only its hash is stored)';

    public function handle(KeyManager $keys)
    {
        $name = trim((string) $this->option('name'));
        if ($name === '') {
            $this->error('--name is required.');

            return 1;
        }

        $scopes = $this->option('scopes') ? explode(',', $this->option('scopes')) : config('service_api.scopes');

        try {
            $result = $keys->create((int) $this->argument('company'), $name, $scopes, $this->option('days') ? now()->addDays((int) $this->option('days')) : null);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $key = $result['key'];
        $this->info("Created key #{$key->id} ({$key->key_prefix}) for company {$key->company_id}: ".implode(', ', $key->scopes));
        $this->line('Expires: '.($key->expires_at ? $key->expires_at->toDateTimeString() : 'never'));
        $this->newLine();
        $this->warn('Copy the key now. It is not stored and cannot be shown again:');
        $this->line($result['token']);

        return 0;
    }
}
