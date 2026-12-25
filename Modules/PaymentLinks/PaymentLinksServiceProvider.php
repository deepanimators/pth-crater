<?php

namespace Modules\PaymentLinks;

use Illuminate\Support\ServiceProvider;
use Modules\PaymentLinks\Gateways\FakeGateway;
use Modules\PaymentLinks\Gateways\PaymentGateway;
use Modules\PaymentLinks\Gateways\RazorpayGateway;
use Modules\PaymentLinks\Services\InvoicePaymentRecorder;
use Modules\PaymentLinks\Services\PaymentRecorder;

/** Cheap by design (booted on every request): only container bindings. */
class PaymentLinksServiceProvider extends ServiceProvider
{
    public function register()
    {
        // PAYMENT_LINKS_DRIVER=fake keeps staging/local environments off the real Razorpay API
        $this->app->bindIf(PaymentGateway::class, function () {
            return env('PAYMENT_LINKS_DRIVER', 'razorpay') === 'fake' ? new FakeGateway() : new RazorpayGateway();
        });
        $this->app->bindIf(PaymentRecorder::class, InvoicePaymentRecorder::class);
    }
}
