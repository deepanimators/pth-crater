<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inventory module. Only NEW tables (no existing table is altered, so pooled-connection cached plans are
 * unaffected). Money = minor units (bigint). Quantities = decimal(18,4). Every table carries company_id.
 * HSN/SAC and GST rate stay on `items` (GST columns migration); inventory_items links to items.
 */
class CreateInventoryTables extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('inventory_warehouses')) {
            Schema::create('inventory_warehouses', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->string('name');
                $t->string('code', 20)->nullable();
                $t->text('address')->nullable();
                $t->boolean('is_default')->default(false);
                $t->boolean('is_active')->default(true);
                $t->timestamps();
                $t->unique(['company_id', 'name']);
            });
        }

        if (! Schema::hasTable('inventory_items')) {
            Schema::create('inventory_items', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->unsignedInteger('item_id');
                $t->string('sku', 60)->nullable();
                $t->boolean('track_batches')->default(false);
                $t->boolean('track_serials')->default(false);
                $t->decimal('reorder_level', 18, 4)->default(0);
                $t->decimal('reorder_qty', 18, 4)->default(0);
                $t->decimal('last_unit_cost', 18, 4)->default(0);   // minor units per unit, used for negative-stock shortfalls
                $t->boolean('is_active')->default(true);
                $t->timestamps();
                $t->unique(['company_id', 'item_id']);
            });
        }

        if (! Schema::hasTable('inventory_batches')) {
            Schema::create('inventory_batches', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->unsignedBigInteger('inventory_item_id');
                $t->string('batch_no', 60);
                $t->date('expiry_date')->nullable();
                $t->timestamps();
                $t->unique(['company_id', 'inventory_item_id', 'batch_no'], 'inv_batch_unique');
            });
        }

        if (! Schema::hasTable('inventory_serials')) {
            Schema::create('inventory_serials', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->unsignedBigInteger('inventory_item_id');
                $t->string('serial_no', 80);
                $t->unsignedBigInteger('warehouse_id')->nullable();
                $t->string('status', 12)->default('in_stock');       // in_stock | issued
                $t->unsignedBigInteger('receipt_movement_id')->nullable();
                $t->unsignedBigInteger('issue_movement_id')->nullable();
                $t->timestamps();
                $t->unique(['company_id', 'inventory_item_id', 'serial_no'], 'inv_serial_unique');
            });
        }

        if (! Schema::hasTable('inventory_balances')) {
            Schema::create('inventory_balances', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->unsignedBigInteger('inventory_item_id');
                $t->unsignedBigInteger('warehouse_id');
                $t->decimal('qty', 18, 4)->default(0);
                $t->bigInteger('value')->default(0);                  // minor units, ties to the inventory asset account
                $t->timestamps();
                $t->unique(['company_id', 'inventory_item_id', 'warehouse_id'], 'inv_bal_unique');
            });
        }

        if (! Schema::hasTable('inventory_layers')) {
            Schema::create('inventory_layers', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->unsignedBigInteger('inventory_item_id');
                $t->unsignedBigInteger('warehouse_id');
                $t->unsignedBigInteger('batch_id')->nullable();
                $t->unsignedBigInteger('movement_id')->nullable();
                $t->date('received_date');
                $t->decimal('qty_initial', 18, 4);
                $t->decimal('qty_remaining', 18, 4);
                $t->bigInteger('value_initial');
                $t->bigInteger('value_remaining');
                $t->timestamps();
                $t->index(['company_id', 'inventory_item_id', 'warehouse_id', 'received_date'], 'inv_layer_pick');
            });
        }

        if (! Schema::hasTable('inventory_layer_uses')) {
            Schema::create('inventory_layer_uses', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->unsignedBigInteger('movement_id');
                $t->unsignedBigInteger('layer_id');
                $t->decimal('qty', 18, 4);
                $t->bigInteger('value');
                $t->index('movement_id');
            });
        }

        if (! Schema::hasTable('inventory_movements')) {
            Schema::create('inventory_movements', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->unsignedBigInteger('inventory_item_id');
                $t->unsignedBigInteger('warehouse_id');
                $t->string('type', 20);                               // receipt|issue|adjustment|transfer_out|transfer_in|reversal
                $t->decimal('qty', 18, 4);                            // signed: + in, - out
                $t->bigInteger('value');                              // signed minor units (same sign as qty)
                $t->date('movement_date');
                $t->unsignedBigInteger('batch_id')->nullable();
                $t->text('serials')->nullable();                      // JSON list
                $t->string('source_type', 30)->nullable();            // invoice | bill | manual
                $t->unsignedBigInteger('source_id')->nullable();
                $t->unsignedBigInteger('source_line_id')->nullable();
                $t->string('transfer_ref', 40)->nullable();
                $t->string('counter_account_code', 20)->nullable();   // ledger counter-account decided at posting time
                $t->unsignedBigInteger('reversal_of')->nullable();
                $t->timestamp('reversed_at')->nullable();
                $t->string('reference')->nullable();
                $t->text('note')->nullable();
                $t->unsignedInteger('creator_id')->nullable();
                $t->decimal('qty_after', 18, 4)->default(0);
                $t->bigInteger('value_after')->default(0);
                $t->timestamps();
                $t->index(['company_id', 'inventory_item_id', 'warehouse_id', 'movement_date'], 'inv_mov_ledger');
                $t->index(['company_id', 'source_type', 'source_id'], 'inv_mov_source');
            });
        }
    }

    public function down()
    {
        foreach (['inventory_movements', 'inventory_layer_uses', 'inventory_layers', 'inventory_balances', 'inventory_serials', 'inventory_batches', 'inventory_items', 'inventory_warehouses'] as $table) {
            Schema::dropIfExists($table);
        }
    }
}
