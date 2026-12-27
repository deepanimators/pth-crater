<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Push notifications: one row per installed app (Expo push token) and the tickets Expo returned (to read receipts later).
 * Additive and idempotent (hasTable guards); no existing table is altered. Apply on the UNPOOLED host after a backup.
 */
class CreateDeviceTokensAndPushTickets extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('device_tokens')) {
            Schema::create('device_tokens', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('user_id');
                $table->unsignedInteger('company_id')->nullable(); // company that was active when the device registered
                $table->string('platform', 16);                    // ios | android
                $table->string('token', 255)->unique();
                $table->string('app_version', 32)->nullable();
                $table->timestamp('last_seen')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'company_id']);
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('push_tickets')) {
            Schema::create('push_tickets', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('ticket_id', 100)->unique();
                $table->string('token', 255);
                $table->timestamp('created_at')->nullable();
                $table->index('created_at');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('push_tickets');
        Schema::dropIfExists('device_tokens');
    }
}
