<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TOTP MFA per user. Purely additive (new table) — no plan-cache risk on the pooled connection.
 * Apply with the UNPOOLED host after a backup (CLAUDE.md).
 */
class CreateUserMfaTable extends Migration
{
    public function up()
    {
        if (Schema::hasTable('user_mfa')) {
            return;
        }

        Schema::create('user_mfa', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->text('secret');                       // Crypt::encryptString(base32 secret)
            $table->text('recovery_codes')->nullable();   // JSON list of HMAC-SHA256 hashes (single use)
            $table->timestamp('confirmed_at')->nullable();
            $table->unsignedBigInteger('last_used_step')->nullable(); // TOTP replay guard
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        });
    }

    public function down()
    {
        Schema::dropIfExists('user_mfa');
    }
}
