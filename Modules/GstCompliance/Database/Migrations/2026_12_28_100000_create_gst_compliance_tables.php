<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GST compliance module (slug gst-compliance): GSP credentials, async outbox, e-invoice, e-way bill, GSTR-2B
 * reconciliation and TDS. Only NEW tables; nothing existing is altered. Money = minor units (bigint).
 * Run on the UNPOOLED host after a backup (see CLAUDE.md).
 */
class CreateGstComplianceTables extends Migration
{
    public function up()
    {
        $this->make('gst_gsp_credentials', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedInteger('company_id');
            $t->string('gstin', 15);
            $t->string('provider', 30);
            $t->boolean('sandbox')->default(true);
            $t->boolean('einvoice_enabled')->default(false);
            $t->boolean('ewb_enabled')->default(false);
            $t->text('payload');                         // Crypt::encryptString(json credentials)
            $t->text('token')->nullable();               // Crypt::encryptString(json {token, expires_at})
            $t->timestamp('token_expires_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'gstin']);
        });

        $this->make('gst_outbox', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedInteger('company_id');
            $t->string('type', 40);                      // einvoice.generate | einvoice.cancel | ewb.* | ims.sync
            $t->string('subject_type', 30)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('idempotency_key', 80);
            $t->text('payload');
            $t->string('status', 12)->default('pending'); // pending | processing | done | dead
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->unsignedSmallInteger('max_attempts')->default(8);
            $t->unsignedBigInteger('next_attempt_at')->default(0);
            $t->unsignedBigInteger('locked_until')->default(0);
            $t->text('last_error')->nullable();
            $t->string('last_error_kind', 20)->nullable();
            $t->text('result')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'idempotency_key']);
            $t->index(['status', 'next_attempt_at']);
            $t->index(['company_id', 'subject_type', 'subject_id']);
        });

        $this->make('gst_einvoices', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedInteger('company_id');
            $t->unsignedBigInteger('invoice_id');
            $t->string('gstin', 15);
            $t->string('status', 16)->default('pending'); // pending | generated | failed | cancel_pending | cancelled
            $t->string('payload_hash', 64)->nullable();
            $t->longText('payload')->nullable();
            $t->string('irn', 64)->nullable();
            $t->string('ack_no', 30)->nullable();
            $t->timestamp('ack_date')->nullable();
            $t->longText('signed_invoice')->nullable();
            $t->longText('signed_qr')->nullable();
            $t->string('cancel_reason_code', 2)->nullable();
            $t->string('cancel_remark', 100)->nullable();
            $t->timestamp('cancelled_at')->nullable();
            $t->text('last_error')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'invoice_id']);
            $t->index(['company_id', 'status']);
            $t->index('irn');
        });

        $this->make('gst_ewaybills', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedInteger('company_id');
            $t->unsignedBigInteger('invoice_id')->nullable();
            $t->string('gstin', 15);
            $t->string('status', 16)->default('pending'); // pending | generated | failed | cancelled | expired
            $t->string('payload_hash', 64)->nullable();
            $t->longText('payload')->nullable();
            $t->string('ewb_no', 20)->nullable();
            $t->timestamp('ewb_date')->nullable();
            $t->timestamp('valid_upto')->nullable();
            $t->unsignedInteger('distance_km')->default(0);
            $t->string('vehicle_no', 15)->nullable();
            $t->string('transporter_id', 15)->nullable();
            $t->string('trans_mode', 1)->nullable();
            $t->text('vehicle_history')->nullable();
            $t->string('cancel_reason_code', 2)->nullable();
            $t->string('cancel_remark', 100)->nullable();
            $t->timestamp('cancelled_at')->nullable();
            $t->text('last_error')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status']);
            $t->index(['company_id', 'invoice_id']);
            $t->index('ewb_no');
        });

        $this->make('gst_gstr2b_imports', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedInteger('company_id');
            $t->string('gstin', 15);
            $t->string('period', 6);                     // MMYYYY
            $t->string('source', 12)->default('file');   // file | gsp
            $t->string('payload_hash', 64);
            $t->unsignedInteger('entry_count')->default(0);
            $t->timestamps();
            $t->unique(['company_id', 'gstin', 'period', 'payload_hash'], 'gst_2b_imp_uq');
        });

        $this->make('gst_gstr2b_entries', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedInteger('company_id');
            $t->unsignedBigInteger('import_id');
            $t->string('gstin', 15);                     // recipient (our) GSTIN
            $t->string('period', 6);
            $t->string('section', 6);                    // b2b | cdnr
            $t->string('doc_type', 3);                   // INV | CRN | DBN
            $t->string('supplier_gstin', 15);
            $t->string('supplier_name')->nullable();
            $t->string('doc_no', 40);
            $t->date('doc_date')->nullable();
            $t->bigInteger('doc_value')->default(0);
            $t->bigInteger('taxable')->default(0);
            $t->bigInteger('igst')->default(0);
            $t->bigInteger('cgst')->default(0);
            $t->bigInteger('sgst')->default(0);
            $t->bigInteger('cess')->default(0);
            $t->string('pos', 2)->nullable();
            $t->boolean('reverse_charge')->default(false);
            $t->string('itc_avail', 1)->default('Y');
            $t->string('itc_reason', 60)->nullable();
            $t->string('match_status', 16)->default('unmatched'); // exact | tolerance | fuzzy | missing_in_books
            $t->unsignedBigInteger('bill_id')->nullable();
            $t->text('match_diff')->nullable();
            $t->string('ims_action', 10)->default('pending');      // pending | accepted | rejected
            $t->string('ims_synced', 10)->nullable();             // action last pushed to the portal
            $t->timestamps();
            $t->unique(['company_id', 'gstin', 'period', 'section', 'supplier_gstin', 'doc_type', 'doc_no'], 'gst_2b_ent_uq');
            $t->index(['company_id', 'period', 'match_status']);
            $t->index('bill_id');
        });

        $this->make('tds_challans', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedInteger('company_id');
            $t->string('fy', 7);                         // 2026-27
            $t->unsignedTinyInteger('quarter');
            $t->string('section_code', 30);
            $t->string('bsr_code', 7)->nullable();
            $t->string('challan_serial', 5)->nullable();
            $t->date('deposit_date')->nullable();
            $t->bigInteger('tds_amount')->default(0);
            $t->bigInteger('surcharge')->default(0);
            $t->bigInteger('cess')->default(0);
            $t->bigInteger('interest')->default(0);
            $t->bigInteger('fee')->default(0);
            $t->bigInteger('total')->default(0);
            $t->string('status', 10)->default('pending'); // pending (not yet paid) | paid | verified (CIN matched on the TIN site)
            $t->timestamps();
            $t->index(['company_id', 'fy', 'quarter']);
        });

        $this->make('tds_deductions', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedInteger('company_id');
            $t->unsignedBigInteger('vendor_id')->nullable();
            $t->unsignedBigInteger('bill_id')->nullable();
            $t->unsignedBigInteger('challan_id')->nullable();
            $t->string('section_code', 30);
            $t->string('deductee_name');
            $t->string('deductee_pan', 10)->nullable();
            $t->boolean('deductee_individual')->default(false);   // individual / HUF -> section's individual rate
            $t->boolean('deductee_company')->default(false);      // deductee code 01 (company) vs 02 (other than company)
            $t->bigInteger('amount_paid')->default(0);
            $t->bigInteger('tds_amount')->default(0);
            $t->unsignedInteger('rate_bp')->default(0);
            $t->date('payment_date');
            $t->date('deduction_date');
            $t->string('fy', 7);
            $t->unsignedTinyInteger('quarter');
            $t->string('certificate_no', 20)->nullable();
            $t->timestamps();
            $t->index(['company_id', 'fy', 'quarter']);
            $t->index(['company_id', 'vendor_id']);
            $t->index('challan_id');
        });
    }

    public function down()
    {
        foreach (['tds_deductions', 'tds_challans', 'gst_gstr2b_entries', 'gst_gstr2b_imports', 'gst_ewaybills', 'gst_einvoices', 'gst_outbox', 'gst_gsp_credentials'] as $t) {
            Schema::dropIfExists($t);
        }
    }

    private function make(string $name, callable $define): void
    {
        if (! Schema::hasTable($name)) {
            Schema::create($name, $define);
        }
    }
}
