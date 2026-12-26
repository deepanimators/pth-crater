<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-Tally-ledger posting lines of an import (one row per ledger line / bill allocation). They carry what the
 * general ledger cannot: which Tally ledger and which bill reference a journal line came from, and the vendor of an
 * AP line (journal_lines only tags customers). Used for the bill-wise AR/AP aging add-in and the tie-out report.
 * Amount is signed minor units, Debit positive. New table only, portable DDL.
 */
class CreateTallyLedgerLines extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('tally_ledger_lines')) {
            Schema::create('tally_ledger_lines', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->unsignedBigInteger('ext_id');                    // tally_external_ids.id of the voucher / opening that produced it
                $t->string('source', 10);                            // opening | voucher
                $t->string('ledger_key', 191);                       // lower-cased Tally ledger name
                $t->string('target_type', 20)->nullable();           // account | customer | vendor
                $t->unsignedBigInteger('target_id')->nullable();
                $t->date('entry_date');
                $t->bigInteger('amount');                            // signed minor units, Dr +
                $t->string('bill_ref', 191)->nullable();
                $t->string('bill_type', 20)->nullable();             // New Ref | Agst Ref | Advance | On Account | Opening | legacy
                $t->date('due_date')->nullable();
                $t->unsignedBigInteger('journal_entry_id')->nullable();
                $t->timestamps();

                $t->index(['company_id', 'ext_id']);
                $t->index(['company_id', 'target_type', 'target_id']);
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('tally_ledger_lines');
    }
}
