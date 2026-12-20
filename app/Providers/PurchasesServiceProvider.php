<?php

namespace Crater\Providers;

use Crater\Models\Bill;
use Crater\Models\BillPayment;
use Crater\Models\Vendor;
use Crater\Services\Accounting\PurchasePostingService;
use Illuminate\Support\ServiceProvider;

/**
 * Keeps the ledger clean when purchase documents disappear through any path (including
 * cascading deletes started elsewhere). Creating/updating goes through BillService, which posts
 * after its transaction commits; these hooks only REMOVE journals of deleted documents.
 */
class PurchasesServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->app->singleton(PurchasePostingService::class);
    }

    public function boot()
    {
        Bill::deleted(function ($bill) {
            app(PurchasePostingService::class)->safely('bill', (int) $bill->id, (int) $bill->company_id);
        });

        BillPayment::deleted(function ($payment) {
            app(PurchasePostingService::class)->safely('bill_payment', (int) $payment->id, (int) $payment->company_id);
        });

        Vendor::deleted(function ($vendor) {
            app(PurchasePostingService::class)->safely('vendor_opening', (int) $vendor->id, (int) $vendor->company_id);
        });
    }
}
