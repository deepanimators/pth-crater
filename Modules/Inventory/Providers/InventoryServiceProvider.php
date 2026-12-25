<?php

namespace Modules\Inventory\Providers;

use Crater\Models\Bill;
use Crater\Models\BillItem;
use Crater\Models\Invoice;
use Crater\Models\InvoiceItem;
use Illuminate\Support\ServiceProvider;
use Modules\Inventory\Services\InventoryQueue;

/**
 * Booted for every request, so it only registers cheap model hooks that note which invoice / bill changed;
 * InventoryQueue syncs stock after the request, and only for companies licensed for the `inventory` module.
 */
class InventoryServiceProvider extends ServiceProvider
{
    public function boot()
    {
        $invoice = function ($model) {
            InventoryQueue::touch('invoice', $model->id, $model->company_id);
        };
        Invoice::saved($invoice);
        Invoice::deleted($invoice);

        $invoiceChild = function ($model) {
            if ($model->invoice_id) {
                InventoryQueue::touch('invoice', $model->invoice_id, $model->company_id ?? Invoice::withoutGlobalScopes()->whereKey($model->invoice_id)->value('company_id'));
            }
        };
        InvoiceItem::saved($invoiceChild);
        InvoiceItem::deleted($invoiceChild);

        $bill = function ($model) {
            InventoryQueue::touch('bill', $model->id, $model->company_id);
        };
        Bill::saved($bill);
        Bill::deleted($bill);

        $billChild = function ($model) {
            if ($model->bill_id) {
                InventoryQueue::touch('bill', $model->bill_id, $model->company_id ?? Bill::withoutGlobalScopes()->whereKey($model->bill_id)->value('company_id'));
            }
        };
        BillItem::saved($billChild);
        BillItem::deleted($billChild);
    }
}
