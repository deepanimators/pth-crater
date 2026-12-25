<?php

namespace Modules\PublicApi\Providers;

use Crater\Models\Customer;
use Crater\Models\Estimate;
use Crater\Models\Expense;
use Crater\Models\Invoice;
use Crater\Models\Payment;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\PublicApi\Http\Middleware\ApiIdempotency;
use Modules\PublicApi\Http\Middleware\AuthenticateApiKey;
use Modules\PublicApi\Http\Middleware\ModuleErrorEnvelope;
use Modules\PublicApi\Http\Middleware\RequireScope;
use Modules\PublicApi\Support\WebhookDispatcher as Webhooks;

/**
 * Registered by ModuleServiceProvider (module.json "providers"). Cheap by design: it only declares routes,
 * middleware aliases and model hooks. Every hook re-checks the licence (ModuleGate) and the tables before it
 * writes, and never throws into the business transaction.
 */
class PublicApiServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(__DIR__.'/../config.php', 'public_api');
    }

    public function boot()
    {
        $router = $this->app['router'];
        $router->aliasMiddleware('public-api.auth', AuthenticateApiKey::class);
        $router->aliasMiddleware('public-api.scope', RequireScope::class);
        $router->aliasMiddleware('public-api.module', ModuleErrorEnvelope::class);
        $router->aliasMiddleware('public-api.idempotent', ApiIdempotency::class);

        if (! $this->app->routesAreCached()) {
            Route::group([], __DIR__.'/../routes/routes.php');
        }

        $this->hookEvents();
    }

    protected function hookEvents(): void
    {
        $emit = function (string $type, string $resource) {
            return function ($model) use ($type, $resource) {
                Webhooks::emit((int) $model->company_id, $type, $resource, (int) $model->id);
            };
        };

        Customer::created($emit('customer.created', 'customer'));
        Customer::updated($emit('customer.updated', 'customer'));
        Estimate::created($emit('estimate.created', 'estimate'));
        Payment::created($emit('payment.received', 'payment'));
        Expense::created($emit('expense.created', 'expense'));
        Invoice::created($emit('invoice.created', 'invoice'));

        Invoice::updated(function ($invoice) {
            $paid = $invoice->wasChanged('paid_status') && $invoice->paid_status === Invoice::STATUS_PAID;
            Webhooks::emit((int) $invoice->company_id, $paid ? 'invoice.paid' : 'invoice.updated', 'invoice', (int) $invoice->id);
        });

        Invoice::deleted(function ($invoice) {
            Webhooks::emit((int) $invoice->company_id, 'invoice.deleted', 'invoice', (int) $invoice->id,
                ['id' => (int) $invoice->id, 'invoice_number' => $invoice->invoice_number, 'deleted' => true]);
        });
    }
}
