<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * B2 GST data model. Additive and nullable only: existing documents, manual tax types and numbering are untouched.
 *  - companies:     own GSTIN + state code (place-of-supply origin); the per-invoice "GST No" dropdown still wins.
 *  - customers:     GSTIN, state code, GST treatment (REGISTERED|UNREGISTERED|COMPOSITION|SEZ|OVERSEAS|CONSUMER).
 *  - items:         HSN/SAC + default GST rate (used by the tax suggestion engine only).
 *  - invoice_items: HSN/SAC snapshot copied from the item at creation.
 *  - invoices:      place of supply (2-digit GST state code, 96 = outside India) + reverse-charge flag.
 * Run on the UNPOOLED host; afterwards clear stale pgbouncer plans (see CLAUDE.md).
 */
class AddGstColumns extends Migration
{
    private function add(string $table, string $column, callable $define): void
    {
        if (Schema::hasTable($table) && ! Schema::hasColumn($table, $column)) {
            Schema::table($table, function (Blueprint $t) use ($define) {
                $define($t);
            });
        }
    }

    public function up()
    {
        $this->add('companies', 'gstin', function ($t) { $t->string('gstin', 15)->nullable(); });
        $this->add('companies', 'state_code', function ($t) { $t->string('state_code', 2)->nullable(); });

        $this->add('customers', 'gstin', function ($t) { $t->string('gstin', 15)->nullable(); });
        $this->add('customers', 'state_code', function ($t) { $t->string('state_code', 2)->nullable(); });
        $this->add('customers', 'gst_treatment', function ($t) { $t->string('gst_treatment', 20)->nullable(); });

        $this->add('items', 'hsn_sac', function ($t) { $t->string('hsn_sac', 10)->nullable(); });
        $this->add('items', 'gst_rate', function ($t) { $t->decimal('gst_rate', 5, 2)->nullable(); });

        $this->add('invoice_items', 'hsn_sac', function ($t) { $t->string('hsn_sac', 10)->nullable(); });

        $this->add('invoices', 'place_of_supply', function ($t) { $t->string('place_of_supply', 2)->nullable(); });
        $this->add('invoices', 'reverse_charge', function ($t) { $t->boolean('reverse_charge')->default(false); });
    }

    public function down()
    {
        foreach ([
            'companies' => ['gstin', 'state_code'],
            'customers' => ['gstin', 'state_code', 'gst_treatment'],
            'items' => ['hsn_sac', 'gst_rate'],
            'invoice_items' => ['hsn_sac'],
            'invoices' => ['place_of_supply', 'reverse_charge'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column)) {
                    Schema::table($table, function (Blueprint $t) use ($column) {
                        $t->dropColumn($column);
                    });
                }
            }
        }
    }
}
