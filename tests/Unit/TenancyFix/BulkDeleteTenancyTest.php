<?php

namespace Tests\Unit\TenancyFix;

use Crater\Models\Customer;
use Crater\Models\Estimate;
use Crater\Models\Expense;
use Crater\Models\Invoice;
use Crater\Models\Item;
use Crater\Models\Payment;
use Crater\Models\RecurringInvoice;
use Crater\Models\User;

/** F2 / P0-2: bulk deletes must ignore ids that belong to another company. */
class BulkDeleteTenancyTest extends TenancyTestCase
{
    public function test_invoice_bulk_delete_ignores_foreign_ids(): void
    {
        $mine = $this->row('invoices', ['company_id' => $this->ca]);
        $foreign = $this->row('invoices', ['company_id' => $this->cb]);

        Invoice::deleteInvoices([$mine, $foreign]);

        $this->assertFalse($this->exists('invoices', $mine));
        $this->assertTrue($this->exists('invoices', $foreign), 'foreign invoice must survive');
    }

    public function test_customer_bulk_delete_ignores_foreign_ids(): void
    {
        $mine = $this->row('customers', ['company_id' => $this->ca]);
        $foreign = $this->row('customers', ['company_id' => $this->cb]);
        $foreignInvoice = $this->row('invoices', ['company_id' => $this->cb, 'customer_id' => $foreign]);

        Customer::deleteCustomers([$mine, $foreign]);

        $this->assertFalse($this->exists('customers', $mine));
        $this->assertTrue($this->exists('customers', $foreign));
        $this->assertTrue($this->exists('invoices', $foreignInvoice), 'foreign customer transactions must survive');
    }

    public function test_payment_bulk_delete_ignores_foreign_ids(): void
    {
        $mine = $this->row('payments', ['company_id' => $this->ca, 'amount' => 100]);
        $foreign = $this->row('payments', ['company_id' => $this->cb, 'amount' => 100]);

        Payment::deletePayments([$mine, $foreign]);

        $this->assertFalse($this->exists('payments', $mine));
        $this->assertTrue($this->exists('payments', $foreign));
    }

    public function test_recurring_invoice_bulk_delete_ignores_foreign_ids(): void
    {
        $mine = $this->row('recurring_invoices', ['company_id' => $this->ca]);
        $foreign = $this->row('recurring_invoices', ['company_id' => $this->cb]);

        RecurringInvoice::deleteRecurringInvoice([$mine, $foreign]);

        $this->assertFalse($this->exists('recurring_invoices', $mine));
        $this->assertTrue($this->exists('recurring_invoices', $foreign));
    }

    public function test_user_bulk_delete_ignores_users_of_other_companies(): void
    {
        $mine = $this->row('users', ['name' => 'Staff A', 'email' => 'sa@x.com', 'password' => 'x']);
        $this->row('user_company', ['user_id' => $mine, 'company_id' => $this->ca]);

        User::deleteUsers([$mine, $this->ub]);

        $this->assertFalse($this->exists('users', $mine));
        $this->assertTrue($this->exists('users', $this->ub), 'owner of company B must survive');
    }

    /** The Item/Expense/Estimate controllers now run exactly this query instead of Model::destroy($ids). */
    public function test_item_expense_estimate_scoped_destroy_pattern_ignores_foreign_ids(): void
    {
        foreach ([['items', Item::class], ['expenses', Expense::class], ['estimates', Estimate::class]] as [$table, $model]) {
            $mine = $this->row($table, ['company_id' => $this->ca]);
            $foreign = $this->row($table, ['company_id' => $this->cb]);

            $model::whereCompany()->whereIn('id', [$mine, $foreign])->get()->each->delete();

            $this->assertFalse($this->exists($table, $mine), $table);
            $this->assertTrue($this->exists($table, $foreign), "$table: foreign row must survive");
        }
    }

    public function test_delete_request_rules_reject_foreign_ids(): void
    {
        foreach ([
            [\Crater\Http\Requests\DeleteInvoiceRequest::class, 'invoices'],
            [\Crater\Http\Requests\DeleteCustomersRequest::class, 'customers'],
            [\Crater\Http\Requests\DeletePaymentsRequest::class, 'payments'],
            [\Crater\Http\Requests\DeleteExpensesRequest::class, 'expenses'],
            [\Crater\Http\Requests\DeleteEstimatesRequest::class, 'estimates'],
            [\Crater\Http\Requests\DeleteItemsRequest::class, 'items'],
        ] as [$class, $table]) {
            $mineId = $this->row($table, ['company_id' => $this->ca]);
            $foreignId = $this->row($table, ['company_id' => $this->cb]);

            $req = $class::create('/x', 'POST', ['ids' => [$foreignId]]);
            $req->headers->set('company', (string) $this->ca);
            $this->assertTrue(\Validator::make($req->all(), $req->rules())->fails(), "$class accepted a foreign id");

            $req = $class::create('/x', 'POST', ['ids' => [$mineId]]);
            $req->headers->set('company', (string) $this->ca);
            $this->assertFalse(\Validator::make($req->all(), $req->rules())->fails(), "$class rejected own id");
        }
    }
}
