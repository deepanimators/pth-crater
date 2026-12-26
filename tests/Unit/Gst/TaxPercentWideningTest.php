<?php

namespace Tests\Unit\Gst;

use Crater\Models\Tax;
use Crater\Models\TaxType;
use Crater\Services\Purchases\BillCalculator;
use Crater\Support\Gst\PlaceOfSupply;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * G3 preparation: the widening migration (decimal(5,2) -> decimal(7,3)) must be idempotent and sqlite-safe, and the code that
 * handles tax percents must carry 0.125 / 0.25 without rounding. The migration is NOT run against Postgres here.
 */
class TaxPercentWideningTest extends TestCase
{
    private function migration()
    {
        include_once base_path('database/migrations/2026_12_30_000000_widen_tax_percent_columns.php');

        return new \WidenTaxPercentColumns();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        // the original 2019 definitions: decimal(5,2)
        Schema::create('tax_types', function ($t) {
            $t->increments('id');
            $t->string('name');
            $t->decimal('percent', 5, 2);
            $t->tinyInteger('compound_tax')->default(0);
            $t->tinyInteger('collective_tax')->default(0);
            $t->text('description')->nullable();
            $t->integer('company_id')->nullable();
            $t->string('type')->nullable();
            $t->timestamps();
        });
        Schema::create('taxes', function ($t) {
            $t->increments('id');
            $t->integer('company_id')->nullable();
            $t->integer('tax_type_id')->nullable();
            $t->string('name');
            $t->decimal('percent', 5, 2);
            $t->bigInteger('amount')->default(0);
            $t->timestamps();
        });
    }

    public function test_needs_widening_decision_table(): void
    {
        $m = $this->migration();
        $this->assertTrue($m->needsWidening(5, 2), 'the 2019 definition');
        $this->assertTrue($m->needsWidening(6, 3), 'scale ok, precision too small for 100.000');
        $this->assertTrue($m->needsWidening(7, 2));
        $this->assertFalse($m->needsWidening(7, 3), 'already widened: idempotent');
        $this->assertFalse($m->needsWidening(10, 4), 'the purchases tables are already wider');
        $this->assertFalse($m->needsWidening(null, null), 'an unconstrained numeric holds anything');
    }

    public function test_up_is_a_noop_on_sqlite_and_repeatable_and_keeps_schema_and_data(): void
    {
        DB::table('tax_types')->insert(['name' => 'GST 18', 'percent' => 18, 'company_id' => 1]);
        $m = $this->migration();

        $m->up();
        $m->up();
        $m->down();

        $this->assertTrue(Schema::hasColumn('tax_types', 'percent'));
        $this->assertTrue(Schema::hasColumn('taxes', 'percent'));
        $this->assertEquals(18, DB::table('tax_types')->value('percent'));
    }

    public function test_casts_and_models_round_trip_fractional_rates_on_sqlite(): void
    {
        $type = TaxType::create(['name' => 'CGST 0.125', 'percent' => 0.125, 'company_id' => 1, 'type' => 'GENERAL']);
        $this->assertSame(0.125, $type->fresh()->percent, 'float cast');

        $tax = Tax::create(['name' => 'CGST 0.125', 'percent' => 0.125, 'amount' => 125, 'company_id' => 1, 'tax_type_id' => $type->id]);
        $this->assertSame(0.125, $tax->fresh()->percent);
        $quarter = TaxType::create(['name' => 'IGST 0.25', 'percent' => 0.25, 'company_id' => 1, 'type' => 'GENERAL']);
        $this->assertSame(0.25, $quarter->fresh()->percent);
    }

    public function test_the_gst_code_paths_keep_three_decimals(): void
    {
        $this->assertSame(['CGST' => 0.125, 'SGST' => 0.125], PlaceOfSupply::components(PlaceOfSupply::INTRA, 0.25));
        $this->assertSame(['CGST' => 9.0, 'SGST' => 9.0], PlaceOfSupply::components(PlaceOfSupply::INTRA, 18));
        $this->assertSame(['CGST' => 1.5, 'SGST' => 1.5], PlaceOfSupply::components(PlaceOfSupply::INTRA, 3));
        $this->assertSame(['IGST' => 0.25], PlaceOfSupply::components(PlaceOfSupply::INTER, 0.25));

        // 100,000.00 at 0.125% + 0.125% (case intra_025_diamond): 125.00 each, 250.00 together = exactly 0.25%
        $c = DB::table('tax_types')->insertGetId(['name' => 'CGST 0.125', 'percent' => 0.125, 'company_id' => 1]);
        $s = DB::table('tax_types')->insertGetId(['name' => 'SGST 0.125', 'percent' => 0.125, 'company_id' => 1]);
        $r = BillCalculator::calculate(1, ['items' => [['quantity' => 1, 'price' => 10000000, 'name' => 'Diamond', 'taxes' => [['tax_type_id' => $c], ['tax_type_id' => $s]]]], 'tax_per_item' => 'YES']);
        $this->assertSame(25000, $r['tax']);
        $this->assertSame([12500, 12500], array_column($r['items'][0]['taxes'], 'amount'));
    }
}
