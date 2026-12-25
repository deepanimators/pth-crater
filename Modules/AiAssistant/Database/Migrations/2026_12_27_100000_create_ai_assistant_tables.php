<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI assistant: per-company settings (ADR-009), token usage ledger (metering + monthly budget) and human-confirmed
 * proposals (ADR-001). Only NEW tables. Raw prompts / answers are never stored (audit log keeps hashes and counts).
 */
class CreateAiAssistantTables extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('ai_settings')) {
            Schema::create('ai_settings', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id')->unique();
                $t->boolean('enabled')->default(false);
                $t->boolean('kill_switch')->default(false);
                $t->unsignedBigInteger('monthly_token_limit')->default(200000);
                $t->string('consent_version', 20)->nullable();
                $t->unsignedInteger('consent_user_id')->nullable();
                $t->timestamp('consent_at')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('ai_usage')) {
            Schema::create('ai_usage', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->unsignedInteger('user_id')->nullable();
                $t->string('period', 7);                       // YYYY-MM
                $t->string('feature', 30);                     // chat | extraction
                $t->string('provider', 30)->nullable();
                $t->string('model', 80)->nullable();
                $t->unsignedBigInteger('prompt_tokens')->default(0);
                $t->unsignedBigInteger('completion_tokens')->default(0);
                $t->unsignedBigInteger('total_tokens')->default(0);
                $t->timestamp('created_at')->nullable();
                $t->index(['company_id', 'period']);
            });
        }

        if (! Schema::hasTable('ai_proposals')) {
            Schema::create('ai_proposals', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->unsignedInteger('user_id');                 // who asked (the model never owns a proposal)
                $t->string('action', 40);
                $t->string('summary', 500);
                $t->text('payload');                            // JSON
                $t->string('status', 12)->default('pending');   // pending | confirmed | rejected | failed | expired
                $t->text('result')->nullable();
                $t->unsignedInteger('decided_by')->nullable();
                $t->timestamp('decided_at')->nullable();
                $t->timestamp('expires_at')->nullable();
                $t->timestamps();
                $t->index(['company_id', 'status']);
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('ai_proposals');
        Schema::dropIfExists('ai_usage');
        Schema::dropIfExists('ai_settings');
    }
}
