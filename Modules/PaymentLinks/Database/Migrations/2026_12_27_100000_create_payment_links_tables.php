<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payment links: per-company gateway credentials (encrypted at rest), one link per invoice request, and the
 * gateway payments reconciled against it. Inbound webhooks are de-duplicated through the existing
 * `webhook_inbox` table. New tables only; money in minor units (paise).
 */
class CreatePaymentLinksTables extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('payment_gateway_credentials')) {
            Schema::create('payment_gateway_credentials', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->string('provider', 20)->default('razorpay');
                $t->text('key_id_enc')->nullable();
                $t->text('key_secret_enc')->nullable();
                $t->text('webhook_secret_enc')->nullable();
                $t->string('webhook_key', 64);                 // unguessable path segment that selects the company on webhooks
                $t->boolean('enabled')->default(true);
                $t->timestamps();

                $t->unique(['company_id', 'provider']);
                $t->unique('webhook_key');
            });
        }

        if (! Schema::hasTable('payment_links')) {
            Schema::create('payment_links', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->unsignedBigInteger('invoice_id');
                $t->unsignedBigInteger('customer_id')->nullable();
                $t->string('provider', 20)->default('razorpay');
                $t->string('gateway_link_id', 100);
                $t->text('short_url')->nullable();
                $t->string('token', 64);                        // public pay-page key (also signed)
                $t->bigInteger('amount');                       // requested, minor units
                $t->bigInteger('amount_paid')->default(0);
                $t->bigInteger('amount_refunded')->default(0);
                $t->string('currency', 3)->default('INR');
                $t->string('status', 20)->default('created');   // created|partially_paid|paid|cancelled|expired|failed
                $t->timestamp('expires_at')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();

                $t->unique('token');
                $t->unique(['company_id', 'provider', 'gateway_link_id']);
                $t->index(['company_id', 'invoice_id']);
            });
        }

        if (! Schema::hasTable('payment_link_payments')) {
            Schema::create('payment_link_payments', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->unsignedBigInteger('payment_link_id');
                $t->string('gateway_payment_id', 100);
                $t->bigInteger('amount');
                $t->bigInteger('refunded_amount')->default(0);
                $t->string('status', 24)->default('captured');  // captured|partially_refunded|refunded
                $t->unsignedBigInteger('payment_id')->nullable(); // TUC Book payment created for it
                $t->text('refund_ids')->nullable();              // json list, de-duplicates refund events
                $t->timestamps();

                $t->unique(['company_id', 'gateway_payment_id']);
                $t->index('payment_link_id');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('payment_link_payments');
        Schema::dropIfExists('payment_links');
        Schema::dropIfExists('payment_gateway_credentials');
    }
}
