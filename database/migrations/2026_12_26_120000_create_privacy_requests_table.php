<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * B8 DPDP: register of data-principal requests (export / erasure / correction) plus an anonymisation marker on customers.
 * Statutory accounting records are retained; personal identifiers are anonymised (see docs/ai-enterprise/06-*.md).
 */
class CreatePrivacyRequestsTable extends Migration
{
    public function up()
    {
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
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });
        }

        if (Schema::hasTable('customers') && ! Schema::hasColumn('customers', 'anonymised_at')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->timestamp('anonymised_at')->nullable();
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('privacy_requests');

        if (Schema::hasColumn('customers', 'anonymised_at')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropColumn('anonymised_at');
            });
        }
    }
}
