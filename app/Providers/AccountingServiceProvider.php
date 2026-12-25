<?php

namespace Crater\Providers;

use Crater\Models\Expense;
use Crater\Models\Invoice;
use Crater\Models\InvoiceItem;
use Crater\Models\Payment;
use Crater\Models\Tax;
use Crater\Services\Accounting\PostingQueue;
use Illuminate\Support\ServiceProvider;

/**
 * Keeps the general ledger in step with invoices, payments and expenses. The model events only note
 * which document changed; PostingQueue posts it once the request/command is finished so the items and
 * taxes (saved after the invoice row) are complete.
 */
class AccountingServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->app->singleton(\Crater\Services\Accounting\PostingService::class);
    }

    public function boot()
    {
        // touch(..., true) = removal event: never gated by the module licence (see PostingQueue docblock)
        $invoice = function ($model) {
            PostingQueue::touch('invoice', $model->id, $model->company_id);
        };
        Invoice::saved($invoice);
        Invoice::deleted(function ($model) {
            PostingQueue::touch('invoice', $model->id, $model->company_id, true);
        });

        // credit that was applied to a deleted invoice goes back to the customer's account
        Invoice::deleted(function ($model) {
            \Crater\Services\Accounting\CreditSettlementService::releaseForInvoice((int) $model->id, (int) $model->company_id);
        });

        $invoiceChild = function ($model) {
            if ($model->invoice_id) {
                PostingQueue::touch('invoice', $model->invoice_id, $model->company_id ?? Invoice::withoutGlobalScopes()->whereKey($model->invoice_id)->value('company_id'));
            }
        };
        InvoiceItem::saved($invoiceChild);
        InvoiceItem::deleted($invoiceChild);
        Tax::saved($invoiceChild);
        Tax::deleted($invoiceChild);

        $payment = function ($model) {
            PostingQueue::touch('payment', $model->id, $model->company_id);
        };
        Payment::saved($payment);
        Payment::deleted(function ($model) {
            PostingQueue::touch('payment', $model->id, $model->company_id, true);
        });

        $expense = function ($model) {
            PostingQueue::touch('expense', $model->id, $model->company_id);
        };
        Expense::saved($expense);
        Expense::deleted(function ($model) {
            PostingQueue::touch('expense', $model->id, $model->company_id, true);
        });
    }
}
