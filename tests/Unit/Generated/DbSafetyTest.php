<?php

namespace Tests\Unit\Generated;

use Tests\Support\SqliteTestCase;

/**
 * Guard + documented gap: these 4 migrations cannot run on sqlite (plpgsql / NOW() / FK to missing tables),
 * so ledger/audit/sales-note tables are NOT available to sqlite tests.
 */
class DbSafetyTest extends SqliteTestCase
{
    public function test_sqlite_memory_and_known_unmigratable_set(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertTrue(\Schema::hasTable('invoices'));
        $this->assertEqualsCanonicalizing([
            '2026_12_21_000000_create_general_ledger_tables.php',
            '2026_12_21_100000_add_bank_feed_columns.php',
            '2026_12_21_100000_create_audit_logs_table.php',
            '2026_12_25_000000_create_sales_notes_advances_expense_taxes.php',
        ], array_keys(self::$skipped));
    }
}
