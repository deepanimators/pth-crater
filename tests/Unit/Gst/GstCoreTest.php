<?php

namespace Tests\Unit\Gst;

use Crater\Services\Gst\GstTaxEngine;
use Crater\Support\Gst\Gstin;
use Crater\Support\Gst\PlaceOfSupply;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GstCoreTest extends TestCase
{
    use BuildsGstFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
    }

    public function test_gstin_checksum_and_state()
    {
        $this->assertTrue(Gstin::isValid('27AAPFU0939F1ZV'));          // widely published sample GSTIN
        $this->assertFalse(Gstin::isValid('27AAPFU0939F1ZA'));         // wrong check character
        $this->assertFalse(Gstin::isValid('27AAPFU0939F1'));           // too short
        $this->assertFalse(Gstin::isValid('00AAPFU0939F1Z0'));         // unknown state
        $this->assertSame('27', Gstin::stateCode('27aapfu0939f1zv '));
        $this->assertSame('AAPFU0939F', Gstin::pan('27AAPFU0939F1ZV'));
        $this->assertTrue(Gstin::isValid($this->gstin('33')));
        $this->assertSame('33', Gstin::stateCodeFromName('Tamil Nadu'));
        $this->assertSame('33', Gstin::stateCodeFromName('33 - Tamil Nadu'));
        $this->assertSame('21', Gstin::stateCodeFromName('Orissa'));
        $this->assertNull(Gstin::stateCodeFromName('Atlantis'));
    }

    /** @dataProvider placeProvider */
    public function test_place_of_supply_matrix($supplier, $recipient, $pos, $supply, $expectedPos)
    {
        $r = PlaceOfSupply::resolve($supplier, $recipient, $pos);
        $this->assertSame($supply, $r['supply'], json_encode($r));
        $this->assertSame($expectedPos, $r['pos'], json_encode($r));
    }

    public function placeProvider()
    {
        $g27 = '27AAPFU0939F1ZV';

        return [
            'same state by gstin' => ['27', ['gstin' => $g27], null, PlaceOfSupply::INTRA, '27'],
            'other state by gstin' => ['33', ['gstin' => $g27], null, PlaceOfSupply::INTER, '27'],
            'state_code field wins over missing gstin' => ['33', ['state_code' => '29'], null, PlaceOfSupply::INTER, '29'],
            'address state name' => ['33', ['state_name' => 'Karnataka'], null, PlaceOfSupply::INTER, '29'],
            'unknown recipient defaults to supplier (intra)' => ['33', [], null, PlaceOfSupply::INTRA, '33'],
            'explicit pos overrides customer state' => ['33', ['gstin' => $g27], '33', PlaceOfSupply::INTRA, '33'],
            'overseas is export' => ['33', ['gst_treatment' => 'OVERSEAS'], null, PlaceOfSupply::EXPORT, '96'],
            'pos 96 is export' => ['33', ['state_code' => '07'], '96', PlaceOfSupply::EXPORT, '96'],
            'sez is always inter even in own state' => ['33', ['gstin' => '33AAAAA0000A1Z5', 'gst_treatment' => 'SEZ'], null, PlaceOfSupply::INTER, '33'],
            'legacy state code is normalised' => ['26', ['state_code' => '25'], null, PlaceOfSupply::INTRA, '26'],
            'supplier unknown' => [null, ['state_code' => '29'], null, PlaceOfSupply::UNDETERMINED, '29'],
        ];
    }

    public function test_components_split()
    {
        $this->assertSame(['CGST' => 9.0, 'SGST' => 9.0], PlaceOfSupply::components(PlaceOfSupply::INTRA, 18));
        $this->assertSame(['CGST' => 1.25, 'SGST' => 1.25], PlaceOfSupply::components(PlaceOfSupply::INTRA, 2.5));
        $this->assertSame(['IGST' => 18.0], PlaceOfSupply::components(PlaceOfSupply::INTER, 18));
        $this->assertSame(['IGST' => 5.0], PlaceOfSupply::components(PlaceOfSupply::EXPORT, 5));
        $this->assertSame([], PlaceOfSupply::components(PlaceOfSupply::UNDETERMINED, 18));
    }

    public function test_engine_suggests_existing_manual_tax_types_and_reports_missing()
    {
        $this->buildSchema();
        \Illuminate\Support\Facades\Schema::create('tax_types', function ($t) {
            $t->increments('id');
            $t->string('name');
            $t->decimal('percent', 5, 2);
            $t->tinyInteger('compound_tax')->default(0);
            $t->tinyInteger('collective_tax')->default(0);
            $t->text('description')->nullable();
            $t->integer('company_id')->nullable();
            $t->string('type')->default('GENERAL');
            $t->timestamps();
        });
        DB::table('tax_types')->insert([
            ['name' => 'CGST 9%', 'percent' => 9, 'company_id' => 1], ['name' => 'SGST 9%', 'percent' => 9, 'company_id' => 1],
            ['name' => 'Custom manual tax', 'percent' => 18, 'company_id' => 1], ['name' => 'CGST 9%', 'percent' => 9, 'company_id' => 2],
        ]);
        $this->customer(1, 'Local', ['gstin' => $this->gstin('33', 'AABCI1111A')]);
        $this->customer(2, 'Far', ['gstin' => $this->gstin('27', 'AABCM2222B')]);

        $engine = new GstTaxEngine();

        $intra = $engine->suggest(1, 1, 18);
        $this->assertSame(PlaceOfSupply::INTRA, $intra['place']['supply']);
        $this->assertCount(2, $intra['tax_types']);
        $this->assertEmpty($intra['missing']);

        $inter = $engine->suggest(1, 2, 18);
        $this->assertSame(PlaceOfSupply::INTER, $inter['place']['supply']);
        $this->assertEmpty($inter['tax_types']);                       // the manual 18% type is not named IGST: never guessed
        $this->assertSame('IGST 18%', $inter['missing'][0]['suggested_name']);

        $created = $engine->createMissing(1, $inter['missing']);
        $this->assertCount(1, $created);
        $this->assertCount(1, $engine->suggest(1, 2, 18)['tax_types']);

        // other tenants' tax types are never used or touched
        $this->assertSame(4, DB::table('tax_types')->where('company_id', 1)->count());
        $this->assertSame(1, DB::table('tax_types')->where('company_id', 2)->count());
    }
}
