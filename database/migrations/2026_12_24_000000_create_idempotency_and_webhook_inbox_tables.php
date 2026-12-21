<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C5 idempotency + C2 cron lease. Purely additive (new tables only) — no plan-cache risk.
 * Apply with the UNPOOLED host (see CLAUDE.md), after a backup.
 *
 *  - idempotency_keys : Idempotency-Key replay store for create endpoints (invoices, payments, customers, expenses)
 *  - webhook_inbox    : every inbound webhook, unique (provider, event_id) => exactly-once processing
 *  - cron_leases      : TTL lease locks for the HTTP scheduler (safe behind pgbouncer, unlike session advisory locks)
 */
class CreateIdempotencyAndWebhookInboxTables extends Migration
{
    public function up()
    {
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->string('key_hash', 64)->unique();      // sha256(user|company|key)
            $table->string('request_hash', 64);            // sha256(method|path|body)
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('method', 10);
            $table->string('path', 191);
            $table->string('state', 12)->default('processing'); // processing|completed
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->string('content_type', 100)->nullable();
            $table->text('response_body')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index('expires_at');
        });

        Schema::create('webhook_inbox', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 32);                 // marketplace
            $table->string('event_id', 128);
            $table->string('type', 80)->nullable();
            $table->string('status', 12)->default('received'); // received|processed|failed|ignored
            $table->text('payload')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'event_id']);
        });

        Schema::create('cron_leases', function (Blueprint $table) {
            $table->string('name', 64)->primary();
            $table->string('owner', 64)->nullable();
            $table->unsignedBigInteger('locked_until')->default(0); // unix seconds
            $table->timestamp('last_run_at')->nullable();
            $table->text('last_result')->nullable();
        });
    }

    public function down()
    {
        Schema::dropIfExists('cron_leases');
        Schema::dropIfExists('webhook_inbox');
        Schema::dropIfExists('idempotency_keys');
    }
}
