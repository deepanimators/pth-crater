<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module kernel: licence cache, per-company enablement, licence event log.
 * Purely additive (new tables only) — no plan-cache risk on the pooled connection.
 * Apply with the UNPOOLED host (see CLAUDE.md), after a backup.
 */
class CreateModuleKernelTables extends Migration
{
    public function up()
    {
        // Denormalised copy of what the verified marketplace token says (UI / reporting). The gate reads
        // the verified token itself; manual rows (source=manual) are honoured only when
        // MODULES_ALLOW_LOCAL_GRANTS is on.
        Schema::create('module_licenses', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('status', 20);              // active|trial|expired|suspended|revoked|grace
            $table->string('plan', 40)->nullable();
            $table->string('source', 20)->default('marketplace'); // marketplace|grandfathered|manual
            $table->string('scope', 20)->default('company');
            $table->json('limits')->nullable();
            $table->json('company_handles')->nullable(); // ["*"] or opaque c_xxxxxxxx handles
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('grace_until')->nullable();
            $table->string('token_kid', 64)->nullable();
            $table->string('token_jti', 100)->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
        });

        // Per-company switch (owner enables a module for a company within the entitled limits).
        Schema::create('company_modules', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id');
            $table->string('slug', 64);
            $table->boolean('enabled')->default(false);
            $table->unsignedBigInteger('enabled_by')->nullable();
            $table->timestamp('enabled_at')->nullable();
            $table->json('config')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'slug']);
            $table->index('slug');
        });

        // Append-only log of licence decisions (refresh_ok, refresh_fail, verify_fail, enabled, disabled,
        // grace_start, expired, revoked, connected, disconnected).
        Schema::create('licence_events', function (Blueprint $table) {
            $table->id();
            $table->timestamp('at')->useCurrent();
            $table->string('type', 40);
            $table->string('slug', 64)->nullable();
            $table->unsignedInteger('company_id')->nullable();
            $table->json('detail')->nullable();

            $table->index(['type', 'at']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('licence_events');
        Schema::dropIfExists('company_modules');
        Schema::dropIfExists('module_licenses');
    }
}
