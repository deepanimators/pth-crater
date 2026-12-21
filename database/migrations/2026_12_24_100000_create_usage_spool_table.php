<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C4 usage spool: metering events are written locally first and shipped to the marketplace in
 * batches (<= 40 KB) with retry/backoff. Additive; apply on the UNPOOLED host after a backup.
 */
class CreateUsageSpoolTable extends Migration
{
    public function up()
    {
        Schema::create('usage_spool', function (Blueprint $table) {
            $table->id();
            $table->string('event_id', 64)->unique();        // dedupe key on the marketplace side too
            $table->string('module', 64);
            $table->string('metric', 64);
            $table->decimal('qty', 20, 4)->default(1);
            $table->string('company_handle', 32)->nullable();  // opaque c_xxxxxxxx
            $table->text('dims')->nullable();                  // json
            $table->timestamp('occurred_at');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedBigInteger('next_attempt_at')->default(0); // unix seconds
            $table->string('last_error', 120)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['sent_at', 'next_attempt_at']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('usage_spool');
    }
}
