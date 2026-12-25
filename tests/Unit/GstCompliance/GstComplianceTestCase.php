<?php

namespace Tests\Unit\GstCompliance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\GstCompliance\Gsp\Adapters\FakeGsp;
use Modules\GstCompliance\Gsp\CredentialStore;
use Modules\GstCompliance\Gsp\GspGateway;
use Modules\GstCompliance\Gsp\GspManager;
use Modules\GstCompliance\Outbox\OutboxService;
use Modules\GstCompliance\Support\Audit;
use Tests\TestCase;
use Tests\Unit\Gst\BuildsGstFixtures;

/**
 * Shared harness: sqlite :memory: only (asserted), the GST invoice fixtures of tests/Unit/Gst, the module's own tables,
 * a FakeGsp registered as provider `fake`, a captured audit trail and a controllable clock. No network: Http calls are
 * never made by anything under test (the real adapters are inert skeletons) and Http::fake() is armed as a tripwire.
 */
abstract class GstComplianceTestCase extends TestCase
{
    use BuildsGstFixtures;

    /** @var FakeGsp */
    protected $gsp;
    protected $audit = [];
    protected $now;
    protected $sleeps = [];
    protected $g;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'), 'GST compliance tests must run on sqlite :memory:');

        \Illuminate\Support\Facades\Http::fake(function () {
            throw new \RuntimeException('A test tried to make a real HTTP request.');
        });

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->app->forgetInstance('encrypter');
        \Illuminate\Support\Facades\Crypt::clearResolvedInstances();

        $this->buildSchema();
        Schema::table('addresses', function ($t) {
            $t->integer('company_id')->nullable();
        });
        DB::table('companies')->insert(['id' => 2, 'name' => 'Other Co', 'gstin' => $this->gstin('27', 'AAACO9999Z'), 'state_code' => '27']);
        $this->buildPurchaseSchema();

        (include_once base_path('Modules/GstCompliance/Database/Migrations/2026_12_28_100000_create_gst_compliance_tables.php'));
        (new \CreateGstComplianceTables())->up();
        (include_once base_path('database/migrations/2026_12_26_110000_create_tds_tcs_tables.php'));
        (new \CreateTdsTcsTables())->up();

        $this->now = strtotime('2026-12-20 10:00:00');
        $this->gsp = new FakeGsp();
        $this->gsp->clock = function () {
            return $this->now;
        };
        $this->app->make(GspManager::class)->extend('fake', $this->gsp);
        $gateway = new GspGateway($this->app->make(CredentialStore::class), $this->app->make(GspManager::class), function ($ms) {
            $this->sleeps[] = $ms;
        });
        $gateway->clock = function () {
            return $this->now;
        };
        $this->app->instance(GspGateway::class, $gateway);
        $this->app->make(OutboxService::class)->useGate(function () {
            return true;
        })->clock = function () {
            return $this->now;
        };

        $this->audit = [];
        Audit::capture(function ($e) {
            $this->audit[] = $e;
        });
    }

    protected function tearDown(): void
    {
        Audit::capture(null);
        parent::tearDown();
    }

    protected function buildPurchaseSchema(): void
    {
        Schema::create('vendors', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->string('name');
            $t->string('gstin', 20)->nullable();
            $t->string('pan', 20)->nullable();
        });
        Schema::create('bills', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->integer('vendor_id');
            $t->string('bill_number');
            $t->string('vendor_bill_number')->nullable();
            $t->date('bill_date');
            $t->string('status')->default('RECEIVED');
            $t->bigInteger('sub_total')->default(0);
            $t->bigInteger('discount_val')->default(0);
            $t->bigInteger('tax')->default(0);
            $t->bigInteger('total')->default(0);
            $t->decimal('exchange_rate', 15, 6)->default(1);
        });
        Schema::create('bill_items', function ($t) {
            $t->increments('id');
            $t->integer('bill_id');
        });
        Schema::create('bill_taxes', function ($t) {
            $t->increments('id');
            $t->integer('bill_id')->nullable();
            $t->integer('bill_item_id')->nullable();
            $t->integer('company_id')->nullable();
            $t->string('name');
            $t->bigInteger('amount')->default(0);
            $t->bigInteger('base_amount')->default(0);
            $t->boolean('itc_eligible')->default(true);
        });
    }

    /** A purchase bill with CGST+SGST (or IGST) lines. $taxes = ['CGST' => minor, ...] */
    protected function bill(int $id, int $vendorId, string $vendorBillNo, string $date, int $taxable, array $taxes, bool $itc = true, int $companyId = 1): int
    {
        $tax = array_sum($taxes);
        DB::table('bills')->insert(['id' => $id, 'company_id' => $companyId, 'vendor_id' => $vendorId, 'bill_number' => 'BILL-'.$id, 'vendor_bill_number' => $vendorBillNo,
            'bill_date' => $date, 'sub_total' => $taxable, 'tax' => $tax, 'total' => $taxable + $tax]);
        foreach ($taxes as $name => $amount) {
            DB::table('bill_taxes')->insert(['bill_id' => $id, 'company_id' => $companyId, 'name' => $name, 'amount' => $amount, 'base_amount' => $amount, 'itc_eligible' => $itc]);
        }

        return $id;
    }

    protected function vendor(int $id, string $name, ?string $gstin, int $companyId = 1): int
    {
        DB::table('vendors')->insert(['id' => $id, 'company_id' => $companyId, 'name' => $name, 'gstin' => $gstin, 'pan' => $gstin ? substr($gstin, 2, 10) : null]);

        return $id;
    }

    /** Scenario of tests/Unit/Gst plus the addresses an e-invoice / e-way bill needs. */
    protected function seedComplianceScenario(): array
    {
        $this->g = $this->seedScenario();
        DB::table('addresses')->insert(['company_id' => 1, 'address_street_1' => '12 Anna Salai', 'city' => 'Chennai', 'state' => 'Tamil Nadu', 'zip' => '600002']);
        DB::table('addresses')->insert(['customer_id' => 1, 'type' => 'billing', 'address_street_1' => '5 Mount Road', 'city' => 'Chennai', 'state' => 'Tamil Nadu', 'zip' => '600006']);
        DB::table('addresses')->insert(['customer_id' => 2, 'type' => 'billing', 'address_street_1' => '9 Marine Drive', 'city' => 'Mumbai', 'state' => 'Maharashtra', 'zip' => '400020']);
        DB::table('customers')->where('id', 1)->update(['company_name' => 'Intra Registered Limited']);

        return $this->g;
    }

    protected function enableGsp(int $companyId = 1, ?string $gstin = null, bool $einvoice = true, bool $ewb = true): string
    {
        $gstin = $gstin ?: DB::table('companies')->where('id', $companyId)->value('gstin');
        app(CredentialStore::class)->save($companyId, $gstin, 'fake', ['username' => 'api-user', 'password' => 'S3cret-pw', 'client_secret' => 'cs-123'], true, $einvoice, $ewb);

        return $gstin;
    }

    protected function drain(?int $companyId = null): array
    {
        return app(OutboxService::class)->process(30.0, $companyId);
    }

    protected function fixture(string $name): array
    {
        return json_decode(file_get_contents(__DIR__.'/fixtures/'.$name), true);
    }
}
