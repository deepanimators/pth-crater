<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Purchases & payables: vendors, vendor addresses, bills (+items, +taxes), bill payments and
 * received vendor estimates. Only NEW tables are created (no existing table is altered), so
 * cached query plans behind the pooled connection are not affected. Money is minor units (bigint).
 */
class CreatePurchasesTables extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('vendors')) {
            Schema::create('vendors', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->string('name');                       // display name
                $table->string('contact_name')->nullable();
                $table->string('company_name')->nullable();
                $table->string('email')->nullable();
                $table->string('phone')->nullable();
                $table->string('website')->nullable();
                $table->string('gstin', 20)->nullable();
                $table->string('pan', 20)->nullable();
                $table->unsignedInteger('currency_id')->nullable();
                $table->unsignedSmallInteger('payment_terms_days')->default(30);
                $table->bigInteger('opening_balance')->default(0);   // amount we owed at go-live (credit to AP)
                $table->date('opening_balance_date')->nullable();
                $table->boolean('is_active')->default(true);
                $table->text('notes')->nullable();
                $table->unsignedInteger('creator_id')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'name']);
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('vendor_addresses')) {
            Schema::create('vendor_addresses', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('vendor_id');
                $table->unsignedInteger('company_id');
                $table->string('type', 20);                   // billing | shipping
                $table->string('name')->nullable();
                $table->string('address_street_1')->nullable();
                $table->string('address_street_2')->nullable();
                $table->string('city')->nullable();
                $table->string('state')->nullable();
                $table->unsignedInteger('country_id')->nullable();
                $table->string('zip', 30)->nullable();
                $table->string('phone')->nullable();
                $table->timestamps();

                $table->index(['vendor_id', 'type']);
                $table->foreign('vendor_id')->references('id')->on('vendors')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('bills')) {
            Schema::create('bills', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->unsignedBigInteger('vendor_id');
                $table->string('bill_number');
                $table->unsignedInteger('sequence_number')->nullable();
                $table->string('vendor_bill_number')->nullable();      // the supplier's own invoice number
                $table->date('bill_date');
                $table->date('due_date')->nullable();
                $table->string('status', 20)->default('DRAFT');          // DRAFT | RECEIVED | COMPLETED
                $table->string('paid_status', 20)->default('UNPAID');    // UNPAID | PARTIALLY_PAID | PAID
                $table->string('tax_per_item', 3)->default('NO');
                $table->string('discount_per_item', 3)->default('NO');
                $table->string('discount_type', 20)->nullable();         // fixed | percentage
                $table->decimal('discount', 15, 4)->default(0);
                $table->bigInteger('discount_val')->default(0);
                $table->bigInteger('sub_total')->default(0);
                $table->bigInteger('tax')->default(0);
                $table->bigInteger('total')->default(0);
                $table->bigInteger('due_amount')->default(0);
                $table->decimal('exchange_rate', 15, 6)->default(1);
                $table->bigInteger('base_discount_val')->default(0);
                $table->bigInteger('base_sub_total')->default(0);
                $table->bigInteger('base_tax')->default(0);
                $table->bigInteger('base_total')->default(0);
                $table->bigInteger('base_due_amount')->default(0);
                $table->unsignedInteger('currency_id')->nullable();
                $table->text('notes')->nullable();
                $table->string('template_name')->nullable();
                $table->string('unique_hash')->nullable();
                $table->unsignedInteger('creator_id')->nullable();
                $table->unsignedBigInteger('vendor_estimate_id')->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'bill_number']);
                $table->index(['company_id', 'vendor_id']);
                $table->index(['company_id', 'status', 'paid_status']);
                $table->index(['company_id', 'due_date']);
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
                $table->foreign('vendor_id')->references('id')->on('vendors')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('bill_items')) {
            Schema::create('bill_items', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('bill_id');
                $table->unsignedInteger('company_id');
                $table->unsignedInteger('item_id')->nullable();
                $table->unsignedInteger('expense_category_id')->nullable();   // picks the expense account
                $table->unsignedBigInteger('account_id')->nullable();         // explicit ledger account override
                $table->string('name');
                $table->text('description')->nullable();
                $table->string('unit_name')->nullable();
                $table->decimal('quantity', 15, 4)->default(1);
                $table->bigInteger('price')->default(0);
                $table->string('discount_type', 20)->nullable();
                $table->decimal('discount', 15, 4)->default(0);
                $table->bigInteger('discount_val')->default(0);
                $table->bigInteger('tax')->default(0);
                $table->bigInteger('total')->default(0);                       // excludes tax (like invoice items)
                $table->decimal('exchange_rate', 15, 6)->default(1);
                $table->bigInteger('base_price')->default(0);
                $table->bigInteger('base_discount_val')->default(0);
                $table->bigInteger('base_tax')->default(0);
                $table->bigInteger('base_total')->default(0);
                $table->timestamps();

                $table->index('bill_id');
                $table->foreign('bill_id')->references('id')->on('bills')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('bill_taxes')) {
            Schema::create('bill_taxes', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('bill_id')->nullable();
                $table->unsignedBigInteger('bill_item_id')->nullable();
                $table->unsignedInteger('company_id');
                $table->unsignedInteger('tax_type_id')->nullable();
                $table->string('name');
                $table->decimal('percent', 10, 4)->default(0);
                $table->smallInteger('compound_tax')->default(0);
                $table->bigInteger('amount')->default(0);
                $table->boolean('itc_eligible')->default(true);               // false => cost of the purchase, not input credit
                $table->decimal('exchange_rate', 15, 6)->default(1);
                $table->bigInteger('base_amount')->default(0);
                $table->unsignedInteger('currency_id')->nullable();
                $table->timestamps();

                $table->index('bill_id');
                $table->index('bill_item_id');
                $table->foreign('bill_id')->references('id')->on('bills')->onDelete('cascade');
                $table->foreign('bill_item_id')->references('id')->on('bill_items')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('bill_payments')) {
            Schema::create('bill_payments', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->unsignedBigInteger('bill_id');
                $table->unsignedBigInteger('vendor_id');
                $table->string('payment_number');
                $table->unsignedInteger('sequence_number')->nullable();
                $table->date('payment_date');
                $table->bigInteger('amount');
                $table->unsignedInteger('payment_method_id')->nullable();
                $table->unsignedBigInteger('account_id')->nullable();         // ledger bank/cash account paid from
                $table->string('reference')->nullable();                      // UTR / cheque no.
                $table->text('notes')->nullable();
                $table->decimal('exchange_rate', 15, 6)->default(1);
                $table->bigInteger('base_amount')->default(0);
                $table->unsignedInteger('currency_id')->nullable();
                $table->string('unique_hash')->nullable();
                $table->unsignedInteger('creator_id')->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'payment_number']);
                $table->index(['company_id', 'vendor_id']);
                $table->index('bill_id');
                $table->foreign('bill_id')->references('id')->on('bills')->onDelete('cascade');
                $table->foreign('vendor_id')->references('id')->on('vendors')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('vendor_estimates')) {
            Schema::create('vendor_estimates', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->unsignedBigInteger('vendor_id');
                $table->string('estimate_number');
                $table->unsignedInteger('sequence_number')->nullable();
                $table->string('vendor_reference')->nullable();
                $table->date('estimate_date');
                $table->date('expiry_date')->nullable();
                $table->string('status', 20)->default('DRAFT');         // DRAFT | RECEIVED | ACCEPTED | REJECTED | CONVERTED
                $table->string('discount_type', 20)->nullable();
                $table->decimal('discount', 15, 4)->default(0);
                $table->bigInteger('discount_val')->default(0);
                $table->bigInteger('sub_total')->default(0);
                $table->bigInteger('tax')->default(0);
                $table->bigInteger('total')->default(0);
                $table->decimal('exchange_rate', 15, 6)->default(1);
                $table->unsignedInteger('currency_id')->nullable();
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('converted_bill_id')->nullable();
                $table->string('unique_hash')->nullable();
                $table->unsignedInteger('creator_id')->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'estimate_number']);
                $table->index(['company_id', 'vendor_id']);
                $table->foreign('vendor_id')->references('id')->on('vendors')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('vendor_estimate_items')) {
            Schema::create('vendor_estimate_items', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('vendor_estimate_id');
                $table->unsignedInteger('company_id');
                $table->unsignedInteger('item_id')->nullable();
                $table->unsignedInteger('expense_category_id')->nullable();
                $table->string('name');
                $table->text('description')->nullable();
                $table->string('unit_name')->nullable();
                $table->decimal('quantity', 15, 4)->default(1);
                $table->bigInteger('price')->default(0);
                $table->bigInteger('total')->default(0);
                $table->jsonb('taxes')->nullable();                      // [{tax_type_id,name,percent,amount,itc_eligible}]
                $table->bigInteger('tax')->default(0);
                $table->timestamps();

                $table->index('vendor_estimate_id');
                $table->foreign('vendor_estimate_id')->references('id')->on('vendor_estimates')->onDelete('cascade');
            });
        }

        // default numbering formats for every existing company (new companies fall back in code)
        $formats = [
            'bill_number_format' => '{{SERIES:BILL}}{{DELIMITER:-}}{{SEQUENCE:6}}{{DELIMITER:/}}{{DATE_FORMAT:m}}{{DELIMITER:/}}{{DATE_FORMAT:Y}}',
            'bill_payment_number_format' => '{{SERIES:PAYOUT}}{{DELIMITER:-}}{{SEQUENCE:6}}',
            'vendor_estimate_number_format' => '{{SERIES:VEST}}{{DELIMITER:-}}{{SEQUENCE:6}}',
        ];

        foreach (DB::table('companies')->pluck('id') as $companyId) {
            foreach ($formats as $option => $value) {
                $exists = DB::table('company_settings')->where('company_id', $companyId)->where('option', $option)->exists();
                if (! $exists) {
                    DB::table('company_settings')->insert([
                        'company_id' => $companyId,
                        'option' => $option,
                        'value' => $value,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    public function down()
    {
        foreach (['vendor_estimate_items', 'vendor_estimates', 'bill_payments', 'bill_taxes', 'bill_items', 'bills', 'vendor_addresses', 'vendors'] as $table) {
            Schema::dropIfExists($table);
        }

        DB::table('company_settings')->whereIn('option', ['bill_number_format', 'bill_payment_number_format', 'vendor_estimate_number_format'])->delete();
    }
}
