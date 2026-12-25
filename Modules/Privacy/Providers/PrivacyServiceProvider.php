<?php

namespace Modules\Privacy\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Privacy (DPDP) module. Cheap on purpose: it only registers routes. Licence enforcement is the `module:privacy` route middleware;
 * migrations are discovered by ModuleServiceProvider from module.json.
 */
class PrivacyServiceProvider extends ServiceProvider
{
    public function boot()
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        Route::prefix('api/v1/privacy')
            ->middleware(['api', 'auth:sanctum', 'mfa', 'company', 'tenant', 'bouncer', 'read-only-role', 'module:privacy'])
            ->group(__DIR__.'/../Routes/api.php');
    }
}
