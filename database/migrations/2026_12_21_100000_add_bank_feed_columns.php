<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddBankFeedColumns extends Migration
{
    public function up()
    {
        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->bigInteger('balance')->nullable()->after('amount');
            $table->unsignedBigInteger('suggested_account_id')->nullable()->after('category_account_id');
            $table->string('suggestion_reason')->nullable()->after('suggested_account_id');
            $table->smallInteger('confidence')->nullable()->after('suggestion_reason');
            $table->unsignedBigInteger('rule_id')->nullable()->after('confidence');

            $table->foreign('suggested_account_id')->references('id')->on('accounts')->onDelete('set null');
            $table->foreign('rule_id')->references('id')->on('categorization_rules')->onDelete('set null');
            $table->index(['company_id', 'matched_type', 'matched_id']);
        });

        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->bigInteger('statement_closing_balance')->nullable();
            $table->date('statement_closing_date')->nullable();
        });
    }

    public function down()
    {
        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->dropForeign(['suggested_account_id']);
            $table->dropForeign(['rule_id']);
            $table->dropIndex(['company_id', 'matched_type', 'matched_id']);
            $table->dropColumn(['balance', 'suggested_account_id', 'suggestion_reason', 'confidence', 'rule_id']);
        });

        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->dropColumn(['statement_closing_balance', 'statement_closing_date']);
        });
    }
}
