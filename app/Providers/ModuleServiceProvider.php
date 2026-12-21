<?php

namespace Crater\Providers;

use Crater\Support\Modules\EntitlementService;
use Crater\Support\Modules\LicenseVerifier;
use Crater\Support\Modules\MarketplaceClient;
use Crater\Support\Modules\MarketplaceSettings;
use Crater\Support\Modules\ModuleGate;
use Crater\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Module kernel: registry of bundled modules, licence verification, marketplace client, entitlement
 * gate. Registered AFTER AppServiceProvider; adds no routes of its own.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->app->singleton(MarketplaceSettings::class);
        $this->app->singleton(ModuleRegistry::class);
        $this->app->singleton(LicenseVerifier::class);
        $this->app->singleton(MarketplaceClient::class);
        $this->app->singleton(EntitlementService::class);
    }

    public function boot()
    {
        // `can('use-module', 'accounting')` / Gate::allows('use-module', 'accounting')
        Gate::define('use-module', function ($user, string $slug) {
            return ModuleGate::allows($slug);
        });

        // Bundled modules may ship their own providers/migrations. A provider must be cheap and must
        // check ModuleGate itself (it is booted for every request).
        try {
            foreach ($this->app->make(ModuleRegistry::class)->all() as $manifest) {
                foreach ($manifest['providers'] as $provider) {
                    if (class_exists($provider)) {
                        $this->app->register($provider);
                    }
                }

                $migrations = $manifest['path'].'/'.trim($manifest['migrations']['path'] ?? 'Database/Migrations', '/');
                if (is_dir($migrations)) {
                    $this->loadMigrationsFrom($migrations);
                }
            }
        } catch (\Throwable $e) {
            // a broken manifest must never take the app down
            error_log('[modules] '.$e->getMessage());
        }
    }
}
