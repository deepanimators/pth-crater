<?php

namespace Modules\GstCompliance\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\GstCompliance\EInvoice\EInvoiceService;
use Modules\GstCompliance\Ewb\EwayBillService;
use Modules\GstCompliance\Gsp\CredentialStore;
use Modules\GstCompliance\Gsp\GspGateway;
use Modules\GstCompliance\Gsp\GspManager;
use Modules\GstCompliance\Gstr2b\Gstr2bService;
use Modules\GstCompliance\Outbox\OutboxService;
use Modules\GstCompliance\Outbox\ServiceJob;

/**
 * Cheap by design (booted on every request): only container bindings + config. Routes are declared in routes/api.php behind
 * `module:gst-compliance`; background work is gated with ModuleGate inside OutboxService.
 */
class GstComplianceServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(__DIR__.'/../config.php', 'gst_compliance');

        $this->app->singleton(CredentialStore::class);
        $this->app->singleton(GspManager::class);
        $this->app->singleton(GspGateway::class, function ($app) {
            return new GspGateway($app->make(CredentialStore::class), $app->make(GspManager::class));
        });

        $this->app->singleton(OutboxService::class, function ($app) {
            $outbox = new OutboxService();
            // handlers resolve their services lazily so that booting the provider never instantiates the HTTP stack
            $lazy = function ($class, $perform, $fail) use ($app) {
                return new ServiceJob(function ($row, $p) use ($app, $class, $perform) {
                    return $app->make($class)->{$perform}($row, $p);
                }, function ($row, $p, $m) use ($app, $class, $fail) {
                    $app->make($class)->{$fail}($row, $p, $m);
                });
            };

            return $outbox
                ->register('einvoice.generate', $lazy(EInvoiceService::class, 'performGenerate', 'failGenerate'))
                ->register('einvoice.cancel', $lazy(EInvoiceService::class, 'performCancel', 'failCancel'))
                ->register('ewb.generate', $lazy(EwayBillService::class, 'performGenerate', 'failGenerate'))
                ->register('ewb.vehicle', $lazy(EwayBillService::class, 'performVehicle', 'failNote'))
                ->register('ewb.extend', $lazy(EwayBillService::class, 'performExtend', 'failNote'))
                ->register('ewb.cancel', $lazy(EwayBillService::class, 'performCancel', 'failNote'))
                ->register('ims.sync', $lazy(Gstr2bService::class, 'performImsSync', 'failImsSync'));
        });

        $this->app->singleton(EInvoiceService::class);
        $this->app->singleton(EwayBillService::class);
        $this->app->singleton(Gstr2bService::class);
    }
}
