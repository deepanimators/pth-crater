<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Presigned uploads: what a client was allowed to upload (company, user, key, declared type/size) so that `confirm` never
 * trusts a client-supplied object key. Additive and idempotent. Apply on the UNPOOLED host after a backup.
 */
class CreateUploadIntentsTable extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('upload_intents')) {
            Schema::create('upload_intents', function (Blueprint $table) {
                $table->string('id', 36)->primary(); // uuid, the public upload_id
                $table->unsignedInteger('company_id');
                $table->unsignedInteger('user_id');
                $table->string('purpose', 32);
                $table->string('disk', 40);
                $table->string('object_key', 255);
                $table->string('content_type', 100);
                $table->unsignedBigInteger('size');
                $table->string('original_name', 120)->nullable();
                $table->string('status', 16)->default('pending'); // pending | confirmed | rejected
                $table->unsignedInteger('expense_id')->nullable();
                $table->unsignedBigInteger('media_id')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('confirmed_at')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'user_id']);
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('upload_intents');
    }
}
