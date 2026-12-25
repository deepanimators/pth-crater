<?php

namespace Tests\Unit\Inventory;

use Crater\Models\Account;
use Crater\Models\CompanySetting;
use Crater\Services\Accounting\AccountResolver;
use Crater\Services\Accounting\LedgerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Inventory\Services\InventoryPostingService;
use Modules\Inventory\Services\StockService;
use Tests\TestCase;

/**
 * Shared sqlite :memory: fixture for the Inventory module: only the tables the module touches are created
 * (never a real database). The real LedgerService uses Postgres-only SQL for numbering, so a recording ledger
 * (same balance rules) is bound instead; the posting code under test is unchanged.
 */
abstract class InventoryTestCase extends TestCase
{
    /** @var RecordingLedger */
    protected $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'), 'tests must run on sqlite');

        Schema::create('companies', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('slug')->nullable();
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->timestamps();
        });
        Schema::create('company_settings', function ($t) {
            $t->id();
            $t->unsignedInteger('company_id')->nullable();
            $t->string('option');
            $t->text('value')->nullable();
            $t->timestamps();
        });
        Schema::create('accounts', function ($t) {
            $t->id();
            $t->unsignedInteger('company_id');
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('code');
            $t->string('name');
            $t->string('type');
            $t->string('subtype')->nullable();
            $t->boolean('is_system')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('items', function ($t) {
            $t->increments('id');
            $t->string('name');
            $t->unsignedInteger('company_id')->nullable();
            $t->string('hsn_sac', 10)->nullable();
            $t->decimal('gst_rate', 5, 2)->nullable();
            $t->timestamps();
        });
        Schema::create('invoices', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('company_id');
            $t->string('status')->default('DRAFT');
            $t->string('invoice_number')->nullable();
            $t->date('invoice_date');
        });
        Schema::create('invoice_items', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('invoice_id');
            $t->unsignedInteger('company_id');
            $t->unsignedInteger('item_id')->nullable();
            $t->decimal('quantity', 15, 2);
        });
        Schema::create('bills', function ($t) {
            $t->id();
            $t->unsignedInteger('company_id');
            $t->string('status')->default('DRAFT');
            $t->string('bill_number')->nullable();
            $t->date('bill_date');
            $t->bigInteger('base_discount_val')->default(0);
        });
        Schema::create('bill_items', function ($t) {
            $t->id();
            $t->unsignedBigInteger('bill_id');
            $t->unsignedInteger('company_id');
            $t->unsignedInteger('item_id')->nullable();
            $t->unsignedInteger('expense_category_id')->nullable();
            $t->unsignedBigInteger('account_id')->nullable();
            $t->decimal('quantity', 15, 4);
            $t->bigInteger('base_total')->default(0);
        });
        Schema::create('expense_categories', function ($t) {
            $t->increments('id');
            $t->string('name');
        });

        (include_once base_path('Modules/Inventory/Database/Migrations/2026_12_27_000000_create_inventory_tables.php'));
        (new \CreateInventoryTables())->up();

        DB::table('companies')->insert([['id' => 1, 'name' => 'A'], ['id' => 2, 'name' => 'B']]);
        foreach ([1, 2] as $company) {
            $this->chart($company);
        }

        $this->ledger = new RecordingLedger();
        $this->app->instance(LedgerService::class, $this->ledger);
        AccountResolver::flush();
        InventoryPostingService::forget();
    }

    protected function chart(int $company): void
    {
        $rows = [['1000', 'Assets', 'asset'], ['1400', 'Inventory', 'asset'], ['2000', 'Liabilities', 'liability'], ['2150', 'GRNI', 'liability'],
            ['5000', 'Expenses', 'expense'], ['5100', 'COGS', 'expense'], ['5900', 'Misc expenses', 'expense'], ['5210', 'Purchases', 'expense']];
        foreach ($rows as [$code, $name, $type]) {
            Account::create(['company_id' => $company, 'code' => $code, 'name' => $name, 'type' => $type, 'is_active' => true]);
        }
    }

    protected function setting(int $company, string $key, $value): void
    {
        CompanySetting::setSettings([$key => $value], $company);
    }

    /** @return array{0:int,1:int} [items.id, inventory_items.id] */
    protected function stockItem(int $company = 1, string $name = 'Widget', array $flags = []): array
    {
        $itemId = DB::table('items')->insertGetId(['name' => $name, 'company_id' => $company, 'hsn_sac' => '8471']);
        $id = DB::table('inventory_items')->insertGetId($flags + ['company_id' => $company, 'item_id' => $itemId, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return [$itemId, $id];
    }

    protected function warehouse(int $company = 1, string $name = 'Main', bool $default = true): int
    {
        return DB::table('inventory_warehouses')->insertGetId(['company_id' => $company, 'name' => $name, 'is_default' => $default, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function stock(): StockService
    {
        return $this->app->make(StockService::class);
    }

    protected function balance(int $item, int $wh): array
    {
        $b = DB::table('inventory_balances')->where(['inventory_item_id' => $item, 'warehouse_id' => $wh])->first();

        return $b ? ['qty' => (float) $b->qty, 'value' => (int) $b->value] : ['qty' => 0.0, 'value' => 0];
    }
}
