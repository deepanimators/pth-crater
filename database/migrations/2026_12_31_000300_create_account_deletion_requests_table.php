<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * In-app account deletion: one row per request (pending -> completed | cancelled | blocked). user_id is deliberately NOT a
 * foreign key: the row is the evidence of the erasure and must outlive any later hard delete of the user. It holds no personal
 * data besides the id. Additive and idempotent. Apply on the UNPOOLED host after a backup.
 */
class CreateAccountDeletionRequestsTable extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('account_deletion_requests')) {
            Schema::create('account_deletion_requests', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('user_id');
                $table->string('status', 16)->default('pending'); // pending | completed | cancelled | blocked
                $table->timestamp('requested_at')->nullable();
                $table->timestamp('scheduled_for')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->text('summary')->nullable();               // json: what the erasure did (counts only)
                $table->timestamps();

                $table->index(['user_id', 'status']);
                $table->index(['status', 'scheduled_for']);
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('account_deletion_requests');
    }
}
