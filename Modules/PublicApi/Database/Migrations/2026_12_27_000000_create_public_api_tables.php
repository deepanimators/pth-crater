<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public API platform. Purely additive (new tables only). Apply with the UNPOOLED host after a backup
 * (see CLAUDE.md). The Idempotency-Key store reuses the existing `idempotency_keys` table.
 */
class CreatePublicApiTables extends Migration
{
    public function up()
    {
        Schema::create('public_api_keys', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->string('name', 120);
            $table->string('prefix', 16)->unique();          // lookup handle, not secret
            $table->string('key_hash', 64);                  // sha256(full token); the token is shown once
            $table->text('scopes');                          // JSON list, e.g. ["invoices:read"]
            $table->unsignedInteger('rate_limit_per_minute')->default(120);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('public_api_webhook_endpoints', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->string('url', 500);
            $table->string('description', 191)->nullable();
            $table->text('events');                          // JSON list of event types, or ["*"]
            $table->text('secret_encrypted');                // Crypt::encryptString(whsec_...); shown once
            $table->string('status', 12)->default('active'); // active|disabled
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->string('disabled_reason', 191)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        // Outbox + delivery log in one table: pending rows are drained by SchedulerRunner.
        Schema::create('public_api_webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('endpoint_id')->index();
            $table->string('event_id', 40)->index();         // stable across retries and replays
            $table->string('event_type', 60);
            $table->string('resource_type', 30)->nullable();
            $table->unsignedBigInteger('resource_id')->nullable();
            $table->text('snapshot')->nullable();            // small fallback payload (deleted resources)
            $table->string('status', 12)->default('pending'); // pending|delivered|dead
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->unsignedBigInteger('locked_until')->default(0);
            $table->unsignedSmallInteger('last_status_code')->nullable();
            $table->string('last_error', 300)->nullable();
            $table->unsignedInteger('last_duration_ms')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->unsignedBigInteger('replay_of')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_attempt_at']);
        });

        Schema::create('public_api_webhook_attempts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('delivery_id')->index();
            $table->unsignedSmallInteger('attempt');
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->string('error', 300)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down()
    {
        Schema::dropIfExists('public_api_webhook_attempts');
        Schema::dropIfExists('public_api_webhook_deliveries');
        Schema::dropIfExists('public_api_webhook_endpoints');
        Schema::dropIfExists('public_api_keys');
    }
}
