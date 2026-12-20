<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Embedded general ledger: chart of accounts, double-entry journal, bank accounts,
 * imported bank transactions and categorisation rules. Money is stored in minor units.
 */
class CreateGeneralLedgerTables extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('accounts')) {
            Schema::create('accounts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->unsignedBigInteger('parent_id')->nullable();
                $table->string('code', 20);
                $table->string('name');
                $table->string('type', 20);
                $table->string('subtype', 40)->nullable();
                $table->boolean('is_system')->default(false);
                $table->boolean('is_active')->default(true);
                $table->text('description')->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'code']);
                $table->index(['company_id', 'type']);
                $table->index('parent_id');
                $table->foreign('parent_id')->references('id')->on('accounts')->onDelete('no action');
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });

            DB::statement("ALTER TABLE accounts ADD CONSTRAINT accounts_type_check CHECK (type IN ('asset','liability','equity','income','expense'))");
        }

        if (! Schema::hasTable('journal_entries')) {
            Schema::create('journal_entries', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->date('entry_date');
                $table->string('number', 30);
                $table->text('memo')->nullable();
                $table->string('source_type', 30)->nullable();
                $table->unsignedBigInteger('source_id')->nullable();
                $table->string('status', 10)->default('posted');
                $table->unsignedBigInteger('reverses_entry_id')->nullable();
                $table->unsignedInteger('creator_id')->nullable();
                $table->bigInteger('total_debit')->default(0);
                $table->bigInteger('total_credit')->default(0);
                $table->timestamps();

                $table->unique(['company_id', 'number']);
                $table->index(['company_id', 'source_type', 'source_id']);
                $table->index(['company_id', 'entry_date']);
                $table->index(['company_id', 'status']);
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
                $table->foreign('reverses_entry_id')->references('id')->on('journal_entries')->onDelete('set null');
            });

            DB::statement("ALTER TABLE journal_entries ADD CONSTRAINT journal_entries_balanced_check CHECK (total_debit = total_credit AND total_debit >= 0)");
            DB::statement("ALTER TABLE journal_entries ADD CONSTRAINT journal_entries_status_check CHECK (status IN ('posted','void'))");
        }

        if (! Schema::hasTable('journal_lines')) {
            Schema::create('journal_lines', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('journal_entry_id');
                $table->unsignedInteger('company_id');
                $table->unsignedBigInteger('account_id');
                $table->bigInteger('debit')->default(0);
                $table->bigInteger('credit')->default(0);
                $table->text('memo')->nullable();
                $table->unsignedBigInteger('customer_id')->nullable();
                $table->smallInteger('line_no')->default(1);
                $table->timestamps();

                $table->index('journal_entry_id');
                $table->index(['company_id', 'account_id']);
                $table->index('customer_id');
                $table->foreign('journal_entry_id')->references('id')->on('journal_entries')->onDelete('cascade');
                $table->foreign('account_id')->references('id')->on('accounts')->onDelete('no action');
            });

            DB::statement('ALTER TABLE journal_lines ADD CONSTRAINT journal_lines_amount_check CHECK (debit >= 0 AND credit >= 0 AND NOT (debit > 0 AND credit > 0))');

            // Deferred guarantee: the lines of an entry always add up to its header totals (debits = credits).
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION journal_entry_lines_balance() RETURNS trigger AS $$
DECLARE
    eid bigint;
    d bigint;
    c bigint;
    td bigint;
    tc bigint;
BEGIN
    eid := COALESCE(NEW.journal_entry_id, OLD.journal_entry_id);
    SELECT COALESCE(SUM(debit),0), COALESCE(SUM(credit),0) INTO d, c FROM journal_lines WHERE journal_entry_id = eid;
    SELECT total_debit, total_credit INTO td, tc FROM journal_entries WHERE id = eid;
    IF NOT FOUND THEN
        RETURN NULL; -- entry deleted (cascade)
    END IF;
    IF d <> c OR d <> td OR c <> tc THEN
        RAISE EXCEPTION 'journal entry % is not balanced (lines %/% header %/%)', eid, d, c, td, tc;
    END IF;
    RETURN NULL;
END;
$$ LANGUAGE plpgsql
SQL);
            DB::unprepared('CREATE CONSTRAINT TRIGGER journal_lines_balance_trg AFTER INSERT OR UPDATE OR DELETE ON journal_lines DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION journal_entry_lines_balance()');
        }

        if (! Schema::hasTable('bank_accounts')) {
            Schema::create('bank_accounts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->unsignedBigInteger('account_id');
                $table->string('name');
                $table->string('institution')->nullable();
                $table->string('last4', 8)->nullable();
                $table->unsignedInteger('currency_id')->nullable();
                $table->string('provider', 20)->default('manual');
                $table->string('provider_item_id')->nullable();
                $table->string('provider_account_id')->nullable();
                $table->text('access_token_encrypted')->nullable();
                $table->text('cursor')->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index('company_id');
                $table->foreign('account_id')->references('id')->on('accounts')->onDelete('no action');
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('bank_transactions')) {
            Schema::create('bank_transactions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->unsignedBigInteger('bank_account_id');
                $table->date('txn_date');
                $table->text('description')->nullable();
                $table->bigInteger('amount');
                $table->string('external_id')->nullable();
                $table->string('fingerprint', 64);
                $table->string('status', 20)->default('uncategorized');
                $table->unsignedBigInteger('category_account_id')->nullable();
                $table->unsignedBigInteger('journal_entry_id')->nullable();
                $table->string('matched_type', 20)->nullable();
                $table->unsignedBigInteger('matched_id')->nullable();
                $table->jsonb('raw')->nullable();
                $table->timestamps();

                $table->unique(['bank_account_id', 'fingerprint']);
                $table->index(['company_id', 'status']);
                $table->index(['bank_account_id', 'txn_date']);
                $table->foreign('bank_account_id')->references('id')->on('bank_accounts')->onDelete('cascade');
                $table->foreign('category_account_id')->references('id')->on('accounts')->onDelete('set null');
                $table->foreign('journal_entry_id')->references('id')->on('journal_entries')->onDelete('set null');
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });

            DB::statement('CREATE UNIQUE INDEX bank_transactions_account_external_unique ON bank_transactions (bank_account_id, external_id) WHERE external_id IS NOT NULL');
            DB::statement("ALTER TABLE bank_transactions ADD CONSTRAINT bank_transactions_status_check CHECK (status IN ('uncategorized','categorized','matched','ignored'))");
        }

        if (! Schema::hasTable('categorization_rules')) {
            Schema::create('categorization_rules', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->string('name');
                $table->string('match_type', 20)->default('contains');
                $table->string('pattern');
                $table->string('direction', 5)->default('any');
                $table->unsignedBigInteger('account_id');
                $table->integer('priority')->default(100);
                $table->boolean('is_active')->default(true);
                $table->integer('times_applied')->default(0);
                $table->timestamps();

                $table->index(['company_id', 'is_active', 'priority']);
                $table->foreign('account_id')->references('id')->on('accounts')->onDelete('cascade');
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });

            DB::statement("ALTER TABLE categorization_rules ADD CONSTRAINT categorization_rules_match_check CHECK (match_type IN ('contains','starts_with','regex') AND direction IN ('any','in','out'))");
        }
    }

    public function down()
    {
        DB::unprepared('DROP TRIGGER IF EXISTS journal_lines_balance_trg ON journal_lines');
        DB::unprepared('DROP FUNCTION IF EXISTS journal_entry_lines_balance()');
        Schema::dropIfExists('categorization_rules');
        Schema::dropIfExists('bank_transactions');
        Schema::dropIfExists('bank_accounts');
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('accounts');
    }
}
