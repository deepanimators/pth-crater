<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Posting outbox (P2-1): a document whose ledger posting failed after its save is parked here and retried by
 * the HTTP scheduler (SchedulerRunner task `posting_outbox`) with back-off. Additive only: one new table, no
 * data change to existing rows; portable (Postgres and sqlite). Run on the unpooled host after a backup.
 *
 * One row per (company, source_type, source_id): re-enqueueing the same document resets that row.
 * status: pending (due at available_at) | processing (claimed, lease in available_at) | blocked (period locked,
 * needs the owner) | dead (gave up after max attempts, needs a person).
 */
class CreatePostingOutboxTable extends Migration
{
    public function up()
    {
        if (Schema::hasTable('posting_outbox')) {
            return;
        }

        Schema::create('posting_outbox', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('company_id');
            $table->string('source_type', 30);
            $table->unsignedBigInteger('source_id');
            $table->string('status', 12)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'source_type', 'source_id'], 'posting_outbox_source_unique');
            $table->index(['status', 'available_at'], 'posting_outbox_due_idx');
        });
    }

    public function down()
    {
        Schema::dropIfExists('posting_outbox');
    }
}
