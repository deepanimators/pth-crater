<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hub <-> TUC Book service API: keys, audit trail and the durable external_ref ledger.
 * Purely additive (new tables only) — no plan-cache risk. Run on the UNPOOLED host after a backup (docs/integrations/hub-billing.md).
 *
 *  - service_api_keys      : company-pinned, scoped, hashed credentials (soft revoke only)
 *  - service_api_audit     : one row per call (no bodies, no PII)
 *  - service_api_documents : durable external_ref ledger (company_id, external_ref) -> document + request fingerprint
 */
class CreateServiceApiTables extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('service_api_keys')) {
            Schema::create('service_api_keys', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->string('name', 120);
                $table->string('key_prefix', 16)->unique();
                $table->string('key_hash', 64);               // sha256 of the secret; the secret itself is never stored
                $table->text('scopes');                        // json list
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->string('last_used_ip', 45)->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->unsignedBigInteger('rotated_from_id')->nullable();
                $table->timestamps();

                $table->index('company_id');
            });
        }

        if (! Schema::hasTable('service_api_audit')) {
            Schema::create('service_api_audit', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('key_id')->nullable();
                $table->unsignedBigInteger('company_id')->nullable();
                $table->string('key_prefix', 16)->nullable();
                $table->string('method', 10);
                $table->string('route', 191);
                $table->unsignedSmallInteger('status');
                $table->string('error_code', 60)->nullable();
                $table->string('idempotency_key', 100)->nullable();
                $table->string('external_ref', 120)->nullable();
                $table->string('ip', 45)->nullable();
                $table->unsignedInteger('tax_rounding_adjust')->default(0); // paise the client tax differed by (accepted within 1 per tax line)
                $table->unsignedInteger('duration_ms')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['key_id', 'created_at']);
                $table->index(['company_id', 'external_ref']);
            });
        }

        if (Schema::hasTable('service_api_audit') && ! Schema::hasColumn('service_api_audit', 'tax_rounding_adjust')) {
            Schema::table('service_api_audit', function (Blueprint $table) {
                $table->unsignedInteger('tax_rounding_adjust')->default(0);
            });
        }

        if (! Schema::hasTable('service_api_documents')) {
            Schema::create('service_api_documents', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->string('external_ref', 120);
                $table->string('kind', 16);                    // invoice | payment | credit_note
                $table->string('request_hash', 64);
                $table->string('state', 10)->default('pending'); // pending | done
                $table->unsignedBigInteger('document_id')->nullable();
                $table->unsignedBigInteger('key_id')->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'external_ref'], 'service_api_documents_ref_unique');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('service_api_documents');
        Schema::dropIfExists('service_api_audit');
        Schema::dropIfExists('service_api_keys');
    }
}
