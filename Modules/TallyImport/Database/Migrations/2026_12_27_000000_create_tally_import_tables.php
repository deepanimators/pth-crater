<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tally import: batches (one upload), chunks (<= 40 KB pieces of the uploaded file, Vercel body limit),
 * parsed records (one row per Tally object, with its plan/result) and the external-id map that makes
 * re-imports idempotent. New tables only, portable DDL (no raw SQL). Money in minor units.
 */
class CreateTallyImportTables extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('tally_import_batches')) {
            Schema::create('tally_import_batches', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('source_format', 10)->nullable();      // xml | json
                $t->string('status', 30)->default('uploading');   // uploading|parsed|running|completed|completed_with_errors
                $t->text('mapping')->nullable();                   // json: group_types, party_kinds, post_opening_balances, opening_date
                $t->text('summary')->nullable();                   // json counters
                $t->unsignedInteger('total_records')->default(0);
                $t->timestamps();

                $t->index(['company_id', 'id']);
            });
        }

        if (! Schema::hasTable('tally_import_chunks')) {
            Schema::create('tally_import_chunks', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('batch_id');
                $t->unsignedInteger('company_id');
                $t->unsignedInteger('idx');
                $t->text('data');
                $t->timestamps();

                $t->unique(['batch_id', 'idx']);
            });
        }

        if (! Schema::hasTable('tally_import_records')) {
            Schema::create('tally_import_records', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('batch_id');
                $t->unsignedInteger('company_id');
                $t->unsignedInteger('seq');
                $t->string('kind', 20);                            // group | ledger | stock_item | voucher
                $t->string('external_id', 191);
                $t->text('payload');                               // normalised json
                $t->string('payload_hash', 64);
                $t->string('status', 12)->default('pending');      // pending | imported | unchanged | skipped | error
                $t->string('action', 12)->nullable();              // create | update | unchanged
                $t->string('target_type', 20)->nullable();         // account | customer | vendor | item | journal_entry
                $t->unsignedBigInteger('target_id')->nullable();
                $t->text('error')->nullable();
                $t->text('note')->nullable();
                $t->timestamps();

                $t->unique(['batch_id', 'kind', 'external_id']);
                $t->index(['batch_id', 'status', 'seq']);
            });
        }

        if (! Schema::hasTable('tally_external_ids')) {
            Schema::create('tally_external_ids', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->string('kind', 20);
                $t->string('external_id', 191);
                $t->string('target_type', 20)->nullable();
                $t->unsignedBigInteger('target_id')->nullable();
                $t->string('payload_hash', 64)->nullable();
                $t->timestamps();

                $t->unique(['company_id', 'kind', 'external_id']);
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('tally_external_ids');
        Schema::dropIfExists('tally_import_records');
        Schema::dropIfExists('tally_import_chunks');
        Schema::dropIfExists('tally_import_batches');
    }
}
