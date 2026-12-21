<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * B6 TDS / TCS configuration masters. Rates are NOT hard-coded: they are seeded per company from config/tax_india.php
 * (php artisan tax:seed-sections) and are editable/versioned by effective_from. Rates are stored in basis points
 * (1% = 100) and thresholds in minor units, matching the rest of the ledger.
 */
class CreateTdsTcsTables extends Migration
{
    public function up()
    {
        foreach (['tds_sections', 'tcs_sections'] as $name) {
            if (Schema::hasTable($name)) {
                continue;
            }

            Schema::create($name, function (Blueprint $table) use ($name) {
                $table->bigIncrements('id');
                $table->unsignedInteger('company_id');
                $table->string('code', 30);
                $table->string('description');
                $table->unsignedInteger('rate_individual_bp');
                $table->unsignedInteger('rate_other_bp');
                $table->unsignedInteger('rate_no_pan_bp')->default(2000);
                $table->bigInteger('threshold_single')->default(0);
                $table->bigInteger('threshold_annual')->default(0);
                $table->boolean('is_active')->default(true);
                $table->string('source', 10)->default('config');
                $table->date('effective_from');
                $table->date('effective_to')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'code', 'effective_from'], $name.'_company_code_from_uq');
                $table->index(['company_id', 'is_active']);
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('tcs_sections');
        Schema::dropIfExists('tds_sections');
    }
}
