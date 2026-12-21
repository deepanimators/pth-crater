<?php

namespace Crater\Providers;

use Crater\Services\Audit\AuditAuthSubscriber;
use Crater\Services\Audit\AuditChildObserver;
use Crater\Services\Audit\AuditFolder;
use Crater\Services\Audit\AuditObserver;
use Crater\Services\Audit\RouteActionAuditor;
use Crater\Services\Audit\AuditService;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the audit trail: model observers (registered only for classes that exist, so models added later
 * such as Vendor/Bill are picked up automatically), folded child observers, auth events and
 * action-level auditing for backups / e-mails / exports.
 */
class AuditServiceProvider extends ServiceProvider
{
    /** Audited models, immediate rows. */
    protected const MODELS = [
        'Invoice', 'Estimate', 'Payment', 'Expense', 'ExpenseCategory', 'Customer', 'CustomerContact', 'Address',
        'Item', 'TaxType', 'Unit', 'PaymentMethod', 'RecurringInvoice', 'CompanySetting', 'Setting', 'Company',
        'User', 'CustomField', 'Note', 'FileDisk', 'ExchangeRateProvider',
        'Account', 'JournalEntry', 'BankAccount', 'BankTransaction', 'CategorizationRule',
        // accounts payable (added by a later work package; skipped while the classes do not exist)
        'Vendor', 'Bill', 'BillPayment', 'BillItem', 'VendorCredit', 'CreditNote',
    ];

    /** Rows folded into the parent invoice/estimate row. */
    protected const CHILDREN = ['InvoiceItem', 'EstimateItem', 'Tax', 'CustomFieldValue'];

    /** Third-party models (Bouncer roles/abilities). */
    protected const EXTERNAL = [
        'Silber\Bouncer\Database\Role',
        'Silber\Bouncer\Database\Ability',
    ];

    public function boot()
    {
        if (! filter_var(env('AUDIT_ENABLED', true), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        foreach (self::MODELS as $name) {
            $class = 'Crater\\Models\\'.$name;
            if (class_exists($class)) {
                $class::observe(AuditObserver::class);
            }
        }

        foreach (self::EXTERNAL as $class) {
            if (class_exists($class)) {
                $class::observe(AuditObserver::class);
            }
        }

        foreach (self::CHILDREN as $name) {
            $class = 'Crater\\Models\\'.$name;
            if (class_exists($class)) {
                $class::observe(AuditChildObserver::class);
            }
        }

        // Audit rows captured inside a transaction are written after the outermost commit and dropped on rollback.
        Event::listen(TransactionCommitted::class, function ($event) {
            if ($event->connection->transactionLevel() === 0) {
                AuditService::drain();
            }
        });
        Event::listen(TransactionRolledBack::class, function ($event) {
            AuditService::discardAbove($event->connection->transactionLevel());
        });

        Event::subscribe(AuditAuthSubscriber::class);
        Event::listen(RequestHandled::class, RouteActionAuditor::class.'@handle');

        // Console commands / jobs have no RequestHandled: flush folded documents when the app shuts down.
        $this->app->terminating(function () {
            AuditFolder::flush();
            AuditService::drain();
        });
    }
}
