<?php

namespace Tests\Unit\Inventory;

use Crater\Models\User;
use Crater\Support\Modules\EntitlementService;
use Crater\Support\Modules\LicenseVerifier;
use Crater\Support\Modules\MarketplaceClient;
use Crater\Support\Modules\MarketplaceSettings;
use Crater\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/** HTTP surface of the module: licence gating, ability check, validation, tenant scoping, error mapping. */
class InventoryApiTest extends InventoryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['marketplace.grandfathered_company_ids' => [1, 2], 'marketplace.allow_local_grants' => false]);
        Schema::create('settings', function ($t) {
            $t->id();
            $t->string('option');
            $t->text('value')->nullable();
            $t->timestamps();
        });
        (include_once base_path('database/migrations/2026_12_22_000000_create_module_kernel_tables.php'));
        (new \CreateModuleKernelTables())->up();
        // non-owners are checked through Rbac (Bouncer abilities), so the Bouncer tables must exist
        (include_once base_path('database/migrations/2021_06_28_105334_create_bouncer_tables.php'));
        (new \CreateBouncerTables())->up();
        if (! Schema::hasTable('users')) {
            Schema::create('users', function ($t) {
                $t->id();
            });
        }
        foreach ([EntitlementService::class, MarketplaceSettings::class, MarketplaceClient::class, LicenseVerifier::class, ModuleRegistry::class] as $abstract) {
            $this->app->forgetInstance($abstract);
        }
        DB::table('companies')->insert(['id' => 3, 'name' => 'C']);

        Route::prefix('/_inv')->middleware('module:inventory')->group(base_path('Modules/Inventory/Routes/api.php'));
    }

    protected function as(bool $owner, int $company = 1)
    {
        $user = new class extends User {
            public $owner = true;

            protected $table = 'users';

            public function isOwner()
            {
                return $this->owner;
            }

            public function can($abilities, $arguments = [])
            {
                return false;
            }
        };
        $user->id = 7;
        $user->owner = $owner;

        return $this->actingAs($user)->withHeaders(['company' => (string) $company]);
    }

    public function test_module_gate_ability_and_validation()
    {
        $this->as(true, 3)->getJson('/_inv/warehouses')->assertStatus(402)->assertJson(['error' => 'module_not_licensed', 'module' => 'inventory']);
        $this->as(false)->postJson('/_inv/warehouses', ['name' => 'X'])->assertStatus(403);
        $this->as(true)->postJson('/_inv/warehouses', [])->assertStatus(422);

        $wh = $this->as(true)->postJson('/_inv/warehouses', ['name' => 'Main', 'is_default' => true])->assertStatus(201)->json('data.id');
        $this->as(true)->postJson('/_inv/warehouses', ['name' => 'Main'])->assertStatus(422);

        $itemId = DB::table('items')->insertGetId(['name' => 'Bolt', 'company_id' => 1]);
        $other = DB::table('items')->insertGetId(['name' => 'Foreign', 'company_id' => 2]);
        $this->as(true)->postJson('/_inv/items', ['item_id' => $other])->assertStatus(422);       // another tenant's item
        $inv = $this->as(true)->postJson('/_inv/items', ['item_id' => $itemId, 'reorder_level' => 5, 'hsn_sac' => '7318'])->assertStatus(201)->json('data.id');
        $this->assertSame('7318', DB::table('items')->where('id', $itemId)->value('hsn_sac'));

        $this->as(true)->postJson('/_inv/movements/receipt', ['inventory_item_id' => $inv, 'warehouse_id' => $wh, 'qty' => 10, 'unit_cost' => 50, 'date' => '2026-01-01'])->assertOk();
        $this->as(true)->postJson('/_inv/movements/issue', ['inventory_item_id' => $inv, 'warehouse_id' => $wh, 'qty' => 99])
            ->assertStatus(422)->assertJsonFragment(['message' => 'Insufficient stock for Bolt: need 99, available 10.']);
        $this->as(true)->postJson('/_inv/movements/issue', ['inventory_item_id' => $inv, 'warehouse_id' => $wh, 'qty' => -1])->assertStatus(422);

        $val = $this->as(true)->getJson('/_inv/reports/valuation?as_of=2026-12-31')->assertOk();
        $this->assertSame(500, $val->json('total_value'));

        // company 2 sees none of company 1's stock
        $this->as(true, 2)->getJson('/_inv/items')->assertOk()->assertJson(['data' => []]);
        $this->as(true, 2)->getJson('/_inv/reports/valuation')->assertJson(['total_value' => 0]);
        $this->as(true, 2)->postJson('/_inv/movements/issue', ['inventory_item_id' => $inv, 'qty' => 1])->assertStatus(422);

        // settings are validated
        $this->as(true)->putJson('/_inv/settings', ['inventory_valuation_method' => 'LIFO'])->assertStatus(422);
        $this->as(true)->putJson('/_inv/settings', ['inventory_valuation_method' => 'FIFO'])->assertOk()->assertJsonPath('data.inventory_valuation_method', 'FIFO');
    }
}
