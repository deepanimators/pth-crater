<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Head anchor of the audit hash chain: one row per chain (company id or "global") holding the id and hash of the
 * newest audit row. AuditService::verify() compares it with the real tail, so deleting the NEWEST rows (which leaves
 * a self-consistent prefix) is detected. Additive and optional: the app keeps working while the table is missing.
 */
class CreateAuditLogHeadsTable extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('audit_log_heads')) {
            Schema::create('audit_log_heads', function (Blueprint $table) {
                $table->string('chain', 32)->primary();
                $table->unsignedBigInteger('last_id');
                $table->char('last_hash', 64);
                $table->timestamp('updated_at', 6)->nullable();
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('audit_log_heads');
    }
}
