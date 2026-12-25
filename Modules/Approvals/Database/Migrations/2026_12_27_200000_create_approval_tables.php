<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Approval workflows: rules (+ steps), requests, an append-only action trail and delegations. New tables
 * only, portable DDL. Amounts are minor units.
 */
class CreateApprovalTables extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('approval_rules')) {
            Schema::create('approval_rules', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->string('name');
                $t->string('document_type', 20);                 // bill | expense | bill_payment | journal_entry
                $t->bigInteger('min_amount')->default(0);        // rule applies when amount >= min_amount ...
                $t->bigInteger('max_amount')->nullable();        // ... and <= max_amount (null = no upper bound)
                $t->string('mode', 12)->default('sequential');   // sequential | any_of
                $t->boolean('allow_self_approval')->default(false);
                $t->boolean('is_active')->default(true);
                $t->unsignedInteger('created_by')->nullable();
                $t->timestamps();

                $t->index(['company_id', 'document_type', 'is_active']);
            });
        }

        if (! Schema::hasTable('approval_rule_steps')) {
            Schema::create('approval_rule_steps', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('rule_id');
                $t->unsignedInteger('company_id');
                $t->unsignedSmallInteger('step_no');
                $t->string('approver_type', 8);                   // user | role
                $t->string('approver_ref', 100);                  // user id, or role name ('owner' = company owner)
                $t->timestamps();

                $t->index(['rule_id', 'step_no']);
            });
        }

        if (! Schema::hasTable('approval_requests')) {
            Schema::create('approval_requests', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->unsignedBigInteger('rule_id')->nullable();
                $t->string('document_type', 20);
                $t->unsignedBigInteger('document_id')->nullable(); // null for journal entries (created on approval)
                $t->bigInteger('amount');
                $t->string('summary')->nullable();
                $t->unsignedInteger('requested_by')->nullable();
                $t->string('status', 12)->default('pending');      // pending | approved | rejected | cancelled | superseded
                $t->unsignedSmallInteger('current_step')->default(1);
                $t->unsignedSmallInteger('total_steps')->default(1);
                $t->text('payload')->nullable();                   // journal entry to post on approval (json)
                $t->unsignedBigInteger('result_ref')->nullable();  // journal entry created on approval
                $t->timestamp('decided_at')->nullable();
                $t->timestamps();

                $t->index(['company_id', 'status']);
                $t->index(['company_id', 'document_type', 'document_id']);
            });
        }

        if (! Schema::hasTable('approval_actions')) {
            Schema::create('approval_actions', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('request_id');
                $t->unsignedInteger('company_id');
                $t->unsignedSmallInteger('step_no')->nullable();
                $t->unsignedInteger('actor_id')->nullable();
                $t->unsignedInteger('on_behalf_of')->nullable();   // delegator, when acting through a delegation
                $t->string('action', 12);                          // submit|approve|reject|comment|cancel|supersede|release
                $t->text('comment')->nullable();
                $t->timestamp('created_at')->nullable();

                $t->index('request_id');
            });
        }

        if (! Schema::hasTable('approval_delegations')) {
            Schema::create('approval_delegations', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->unsignedInteger('from_user_id');
                $t->unsignedInteger('to_user_id');
                $t->timestamp('starts_at');
                $t->timestamp('ends_at');
                $t->timestamp('revoked_at')->nullable();
                $t->unsignedInteger('created_by')->nullable();
                $t->timestamps();

                $t->index(['company_id', 'to_user_id']);
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('approval_delegations');
        Schema::dropIfExists('approval_actions');
        Schema::dropIfExists('approval_requests');
        Schema::dropIfExists('approval_rule_steps');
        Schema::dropIfExists('approval_rules');
    }
}
