<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class AddPerformanceIndexes extends Migration
{
    /**
     * table => [index name => columns]. Foreign key and tenant columns that list
     * and detail endpoints filter or join on; Postgres does not index them itself.
     */
    protected function indexes(): array
    {
        return [
            'invoices' => [
                'invoices_company_date_idx' => ['company_id', 'invoice_date'],
                'invoices_company_paid_status_idx' => ['company_id', 'paid_status'],
                'invoices_company_sequence_idx' => ['company_id', 'sequence_number'],
                'invoices_customer_idx' => ['customer_id'],
                'invoices_unique_hash_idx' => ['unique_hash'],
                'invoices_recurring_invoice_idx' => ['recurring_invoice_id'],
            ],
            'estimates' => [
                'estimates_company_date_idx' => ['company_id', 'estimate_date'],
                'estimates_company_sequence_idx' => ['company_id', 'sequence_number'],
                'estimates_customer_idx' => ['customer_id'],
                'estimates_unique_hash_idx' => ['unique_hash'],
            ],
            'payments' => [
                'payments_company_date_idx' => ['company_id', 'payment_date'],
                'payments_customer_idx' => ['customer_id'],
                'payments_invoice_idx' => ['invoice_id'],
            ],
            'expenses' => [
                'expenses_company_date_idx' => ['company_id', 'expense_date'],
                'expenses_customer_idx' => ['customer_id'],
                'expenses_category_idx' => ['expense_category_id'],
            ],
            'customers' => ['customers_company_idx' => ['company_id']],
            'items' => ['items_company_idx' => ['company_id']],
            'invoice_items' => [
                'invoice_items_invoice_idx' => ['invoice_id'],
                'invoice_items_company_idx' => ['company_id'],
            ],
            'estimate_items' => [
                'estimate_items_estimate_idx' => ['estimate_id'],
                'estimate_items_company_idx' => ['company_id'],
            ],
            'taxes' => [
                'taxes_invoice_idx' => ['invoice_id'],
                'taxes_estimate_idx' => ['estimate_id'],
                'taxes_invoice_item_idx' => ['invoice_item_id'],
                'taxes_estimate_item_idx' => ['estimate_item_id'],
                'taxes_item_idx' => ['item_id'],
            ],
            'recurring_invoices' => ['recurring_invoices_company_idx' => ['company_id']],
            'notes' => ['notes_company_idx' => ['company_id']],
            'units' => ['units_company_idx' => ['company_id']],
            'tax_types' => ['tax_types_company_idx' => ['company_id']],
            'payment_methods' => ['payment_methods_company_idx' => ['company_id']],
            'expense_categories' => ['expense_categories_company_idx' => ['company_id']],
            'custom_fields' => ['custom_fields_company_idx' => ['company_id']],
            'addresses' => [
                'addresses_customer_idx' => ['customer_id'],
                'addresses_company_idx' => ['company_id'],
                'addresses_user_idx' => ['user_id'],
            ],
            'company_settings' => ['company_settings_company_option_idx' => ['company_id', 'option']],
            'custom_field_values' => [
                'custom_field_values_valuable_idx' => ['custom_field_valuable_type', 'custom_field_valuable_id'],
            ],
            'user_company' => [
                'user_company_user_idx' => ['user_id'],
                'user_company_company_idx' => ['company_id'],
            ],
            'user_settings' => ['user_settings_user_key_idx' => ['user_id', 'key']],
            'transactions' => ['transactions_invoice_idx' => ['invoice_id']],
        ];
    }

    public function up()
    {
        $manager = Schema::getConnection()->getDoctrineSchemaManager();

        foreach ($this->indexes() as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $existing = array_keys($manager->listTableIndexes($table));

            foreach ($indexes as $name => $columns) {
                if (in_array($name, $existing) || ! Schema::hasColumns($table, $columns)) {
                    continue;
                }

                Schema::table($table, function ($blueprint) use ($columns, $name) {
                    $blueprint->index($columns, $name);
                });
            }
        }
    }

    public function down()
    {
        $manager = Schema::getConnection()->getDoctrineSchemaManager();

        foreach ($this->indexes() as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $existing = array_keys($manager->listTableIndexes($table));

            foreach (array_keys($indexes) as $name) {
                if (in_array($name, $existing)) {
                    Schema::table($table, function ($blueprint) use ($name) {
                        $blueprint->dropIndex($name);
                    });
                }
            }
        }
    }
}
