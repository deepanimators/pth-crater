<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Privacy module (DPDP). Additive only: new tables, plus nullable columns on the existing `privacy_requests` register
 * (created by 2026_12_26_120000; rows written by the dpdp:* commands keep working). Apply on the UNPOOLED host after a backup.
 */
class CreatePrivacyModuleTables extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('privacy_consents')) {
            Schema::create('privacy_consents', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->string('subject_type', 30);           // customer | vendor | user | other
                $table->unsignedBigInteger('subject_id')->nullable();
                $table->string('subject_ref', 190)->nullable(); // e-mail / phone when there is no row (e.g. a lead)
                $table->string('purpose', 120);
                $table->string('action', 12);                 // granted | withdrawn (append-only log)
                $table->string('notice_version', 40)->nullable();
                $table->string('source', 30)->default('api'); // api | portal | import | paper
                $table->unsignedInteger('recorded_by')->nullable();
                $table->timestamp('recorded_at')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'subject_type', 'subject_id']);
                $table->index(['company_id', 'purpose']);
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('privacy_requests')) {
            Schema::create('privacy_requests', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->string('subject_type', 30);
                $table->unsignedBigInteger('subject_id')->nullable();
                $table->string('type', 20);
                $table->string('status', 20)->default('completed');
                $table->text('summary')->nullable();
                $table->timestamp('requested_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->index(['company_id', 'type']);
            });
        }

        Schema::table('privacy_requests', function (Blueprint $table) {
            foreach ([
                'reference' => fn () => $table->string('reference', 30)->nullable(),
                'requester_name' => fn () => $table->string('requester_name', 190)->nullable(),
                'requester_email' => fn () => $table->string('requester_email', 190)->nullable(),
                'nominee_name' => fn () => $table->string('nominee_name', 190)->nullable(),
                'nominee_relation' => fn () => $table->string('nominee_relation', 80)->nullable(),
                'details' => fn () => $table->text('details')->nullable(),
                'due_at' => fn () => $table->timestamp('due_at')->nullable(),
                'extended_until' => fn () => $table->timestamp('extended_until')->nullable(),
                'extension_reason' => fn () => $table->string('extension_reason', 500)->nullable(),
                'resolution' => fn () => $table->text('resolution')->nullable(),
                'handled_by' => fn () => $table->unsignedInteger('handled_by')->nullable(),
            ] as $column => $add) {
                if (! Schema::hasColumn('privacy_requests', $column)) {
                    $add();
                }
            }
        });

        if (! Schema::hasTable('privacy_breaches')) {
            Schema::create('privacy_breaches', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->string('reference', 30)->nullable();
                $table->string('title', 190);
                $table->text('description')->nullable();
                $table->string('severity', 12)->default('medium');   // low | medium | high | critical
                $table->string('status', 12)->default('open');       // open | contained | closed
                $table->timestamp('occurred_at')->nullable();
                $table->timestamp('discovered_at');                  // the clock starts here
                $table->timestamp('board_notify_due_at');
                $table->timestamp('board_notified_at')->nullable();
                $table->timestamp('principals_notified_at')->nullable();
                $table->unsignedInteger('affected_principals')->nullable();
                $table->text('data_categories')->nullable();
                $table->text('containment')->nullable();
                $table->text('root_cause')->nullable();
                $table->unsignedInteger('reported_by')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'status']);
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('privacy_transfers')) {
            Schema::create('privacy_transfers', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->string('recipient', 190);            // processor / sub-processor
                $table->string('country', 80);
                $table->string('purpose', 255);
                $table->text('data_categories')->nullable();
                $table->string('safeguard', 255)->nullable(); // contract, DPA, encryption ...
                $table->string('legal_basis', 255)->nullable();
                $table->date('started_on')->nullable();
                $table->date('ended_on')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'country']);
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('privacy_retention_policies')) {
            Schema::create('privacy_retention_policies', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->string('category', 40);              // see RetentionService::CATEGORIES
                $table->unsignedSmallInteger('retention_months');
                $table->string('action', 12)->default('review'); // review | anonymise
                $table->string('statutory_basis', 255)->nullable();
                $table->boolean('enabled')->default(true);
                $table->timestamps();

                $table->unique(['company_id', 'category']);
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('privacy_retention_policies');
        Schema::dropIfExists('privacy_transfers');
        Schema::dropIfExists('privacy_breaches');
        Schema::dropIfExists('privacy_consents');
        // privacy_requests belongs to the core migration; only the module's columns are left in place on purpose (data stays).
    }
}
