<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sales credit/debit notes (GSTR-1 CDNR ready), their settlements (apply to invoice / refund / receipt),
 * customer advances (unapplied payments) and the optional GST split of expenses.
 *
 * Only NEW tables are created (no existing table is altered) so cached plans behind the pooled
 * connection are not affected. Money is minor units (bigint). Idempotent (hasTable guards).
 * The only data change is the one-off INSERT of payment_advances rows for existing payments that
 * were saved without an invoice (they are advances by definition).
 */
class CreateSalesNotesAdvancesExpenseTaxes extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('sales_notes')) {
            Schema::create('sales_notes', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->unsignedBigInteger('customer_id');
                $table->unsignedInteger('invoice_id')->nullable();          // original invoice
                $table->string('note_type', 10);                              // CREDIT | DEBIT
                $table->string('document_type', 20)->default('INVOICE');      // INVOICE | BILL_OF_SUPPLY (no tax)
                $table->string('note_number', 100);
                $table->unsignedInteger('sequence_number')->default(0);
                $table->date('note_date');
                $table->string('reason_code', 50)->default('others');         // GST CDNR reason
                $table->text('reason')->nullable();
                $table->text('notes')->nullable();
                // GSTR-1 CDNR fields
                $table->string('place_of_supply', 2)->nullable();             // state code, e.g. 33
                $table->string('supplier_gstin', 15)->nullable();
                $table->string('recipient_gstin', 15)->nullable();
                $table->string('original_invoice_number', 100)->nullable();
                $table->date('original_invoice_date')->nullable();
                $table->boolean('pre_gst')->default(false);
                // amounts
                $table->string('tax_per_item', 3)->default('NO');
                $table->string('discount_type', 20)->nullable();
                $table->decimal('discount', 20, 4)->default(0);
                $table->bigInteger('discount_val')->default(0);
                $table->bigInteger('sub_total')->default(0);
                $table->bigInteger('taxable_value')->default(0);              // sub_total - discount_val
                $table->bigInteger('tax')->default(0);
                $table->bigInteger('cgst_amount')->default(0);
                $table->bigInteger('sgst_amount')->default(0);
                $table->bigInteger('igst_amount')->default(0);
                $table->bigInteger('cess_amount')->default(0);
                $table->bigInteger('other_tax_amount')->default(0);
                $table->bigInteger('total')->default(0);
                $table->bigInteger('settled_amount')->default(0);
                $table->bigInteger('balance')->default(0);                    // total - settled_amount
                $table->string('status', 20)->default('ISSUED');              // ISSUED | PARTIALLY_SETTLED | SETTLED
                $table->unsignedInteger('currency_id')->nullable();
                $table->decimal('exchange_rate', 20, 6)->default(1);
                $table->string('unique_hash', 64)->nullable();
                $table->unsignedInteger('creator_id')->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'note_number']);
                $table->index(['company_id', 'note_type', 'note_date']);
                $table->index(['company_id', 'customer_id']);
                $table->index(['company_id', 'invoice_id']);
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('sales_note_items')) {
            Schema::create('sales_note_items', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('sales_note_id');
                $table->unsignedInteger('company_id');
                $table->unsignedInteger('item_id')->nullable();
                $table->string('name');
                $table->text('description')->nullable();
                $table->string('hsn_sac', 20)->nullable();
                $table->string('unit_name')->nullable();
                $table->decimal('quantity', 20, 4)->default(1);
                $table->bigInteger('price')->default(0);
                $table->string('discount_type', 20)->nullable();
                $table->decimal('discount', 20, 4)->default(0);
                $table->bigInteger('discount_val')->default(0);
                $table->bigInteger('tax')->default(0);
                $table->bigInteger('total')->default(0);                      // excludes tax
                $table->timestamps();

                $table->index('sales_note_id');
                $table->foreign('sales_note_id')->references('id')->on('sales_notes')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('sales_note_taxes')) {
            Schema::create('sales_note_taxes', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('sales_note_id');
                $table->unsignedBigInteger('sales_note_item_id')->nullable();   // null = note-level tax
                $table->unsignedInteger('company_id');
                $table->unsignedInteger('tax_type_id')->nullable();
                $table->string('name');
                $table->decimal('percent', 10, 4)->default(0);
                $table->unsignedSmallInteger('compound_tax')->default(0);
                $table->bigInteger('amount')->default(0);
                $table->string('gst_component', 10)->default('OTHER');          // CGST | SGST | IGST | CESS | OTHER
                $table->timestamps();

                $table->index('sales_note_id');
                $table->foreign('sales_note_id')->references('id')->on('sales_notes')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('credit_settlements')) {
            Schema::create('credit_settlements', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->string('source_type', 20);                              // credit_note | debit_note | payment
                $table->unsignedBigInteger('source_id');
                $table->unsignedBigInteger('customer_id');
                $table->string('kind', 10);                                     // APPLY | REFUND | RECEIPT
                $table->unsignedInteger('invoice_id')->nullable();               // APPLY target
                $table->bigInteger('amount');
                $table->date('settle_date');
                $table->unsignedInteger('payment_method_id')->nullable();
                $table->unsignedBigInteger('account_id')->nullable();           // cash/bank ledger account
                $table->string('reference', 150)->nullable();
                $table->text('notes')->nullable();
                $table->unsignedInteger('creator_id')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'source_type', 'source_id']);
                $table->index(['company_id', 'customer_id']);
                $table->index(['company_id', 'invoice_id']);
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('payment_advances')) {
            Schema::create('payment_advances', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->unsignedBigInteger('payment_id')->unique();
                $table->unsignedBigInteger('customer_id');
                $table->bigInteger('amount');                                   // unapplied portion at entry (excess or full)
                $table->bigInteger('settled_amount')->default(0);              // applied to invoices + refunded
                $table->timestamps();

                $table->index(['company_id', 'customer_id']);
                $table->foreign('payment_id')->references('id')->on('payments')->onDelete('cascade');
            });

            // existing payments saved without an invoice are advances
            DB::statement('INSERT INTO payment_advances (company_id, payment_id, customer_id, amount, settled_amount, created_at, updated_at)
                SELECT company_id, id, customer_id, amount, 0, NOW(), NOW() FROM payments
                WHERE invoice_id IS NULL AND amount > 0 AND company_id IS NOT NULL AND customer_id IS NOT NULL');
        }

        if (! Schema::hasTable('expense_taxes')) {
            Schema::create('expense_taxes', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->unsignedInteger('expense_id');
                $table->unsignedInteger('tax_type_id')->nullable();
                $table->string('name');
                $table->decimal('percent', 10, 4)->default(0);
                $table->bigInteger('amount')->default(0);                       // GST contained in expenses.amount
                $table->boolean('itc_eligible')->default(true);
                $table->timestamps();

                $table->index('expense_id');
                $table->index('company_id');
                $table->foreign('expense_id')->references('id')->on('expenses')->onDelete('cascade');
            });
        }
    }

    public function down()
    {
        foreach (['expense_taxes', 'payment_advances', 'credit_settlements', 'sales_note_taxes', 'sales_note_items', 'sales_notes'] as $t) {
            Schema::dropIfExists($t);
        }
    }
}
