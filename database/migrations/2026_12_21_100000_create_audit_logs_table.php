<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tamper-evident, append-only audit trail (edit log).
 *
 * Every row carries `prev_hash` (hash of the previous row of the same company chain) and `hash`
 * = sha256(prev_hash . canonical payload). A trigger rejects UPDATE/DELETE/TRUNCATE so history cannot be
 * rewritten from the application; the only supported removal path is the documented retention
 * procedure (see docs/audit-log.md): `SET LOCAL audit.retention = 'on'` inside a transaction.
 * No foreign keys on purpose: audit rows must outlive the companies/users they describe.
 */
class CreateAuditLogsTable extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('audit_logs')) {
            Schema::create('audit_logs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('user_name')->nullable();
                $table->string('event', 30);
                $table->string('auditable_type', 120)->nullable();
                $table->string('auditable_id', 64)->nullable();
                $table->string('auditable_label', 255)->nullable();
                $table->jsonb('old_values')->nullable();
                $table->jsonb('new_values')->nullable();
                $table->string('ip', 64)->nullable();
                $table->text('user_agent')->nullable();
                $table->text('url')->nullable();
                $table->string('method', 10)->nullable();
                $table->string('request_id', 64)->nullable();
                $table->char('prev_hash', 64);
                $table->char('hash', 64);
                $table->timestamp('created_at', 6)->useCurrent();

                $table->index(['company_id', 'created_at'], 'audit_logs_company_created_idx');
                $table->index(['auditable_type', 'auditable_id'], 'audit_logs_auditable_idx');
                $table->index('user_id', 'audit_logs_user_idx');
                $table->index(['company_id', 'id'], 'audit_logs_chain_idx');
            });

            DB::statement('ALTER TABLE audit_logs ADD COLUMN changed_fields text[] NULL');
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION audit_logs_block_mutation() RETURNS trigger AS $$
BEGIN
    IF current_setting('audit.retention', true) = 'on' AND TG_OP = 'DELETE' THEN
        RETURN OLD;
    END IF;
    RAISE EXCEPTION 'audit_logs is append-only (% blocked). Use the documented retention procedure.', TG_OP
        USING ERRCODE = 'insufficient_privilege';
END;
$$ LANGUAGE plpgsql;
SQL);

        DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_update_delete ON audit_logs');
        DB::unprepared('CREATE TRIGGER audit_logs_no_update_delete BEFORE UPDATE OR DELETE ON audit_logs FOR EACH ROW EXECUTE FUNCTION audit_logs_block_mutation()');

        DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_truncate ON audit_logs');
        DB::unprepared('CREATE TRIGGER audit_logs_no_truncate BEFORE TRUNCATE ON audit_logs FOR EACH STATEMENT EXECUTE FUNCTION audit_logs_block_mutation()');
    }

    public function down()
    {
        DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_truncate ON audit_logs');
        DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_update_delete ON audit_logs');
        DB::unprepared('DROP FUNCTION IF EXISTS audit_logs_block_mutation()');
        Schema::dropIfExists('audit_logs');
    }
}
