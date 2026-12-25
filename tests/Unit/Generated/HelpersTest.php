<?php

namespace Tests\Unit\Generated;

use Crater\Generators\AppUrlGenerator;
use Crater\Generators\CustomPathGenerator;
use Crater\Models\Currency;
use Crater\Models\CustomField;
use Crater\Models\Estimate;
use Crater\Models\Invoice;
use Crater\Models\Payment;
use Crater\Space\DateFormatter;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\Support\SqliteTestCase;

/** Covers app/Space/helpers.php, DateFormatter, app/Generators/* */
class HelpersTest extends SqliteTestCase
{
    public function test_like_op_is_like_on_sqlite(): void
    {
        // GAP: the pgsql branch (ILIKE) cannot be exercised on sqlite; asserted via driver name only.
        $this->assertSame('LIKE', like_op());
    }

    public function test_respond_json(): void
    {
        $r = respondJson('boom', 'msg');
        $this->assertSame(422, $r->getStatusCode());
        $this->assertSame(['error' => 'boom', 'message' => 'msg'], $r->getData(true));
    }

    public function test_custom_field_value_key(): void
    {
        $this->assertSame('string_answer', getCustomFieldValueKey('Input'));
        $this->assertSame('number_answer', getCustomFieldValueKey('Phone'));
        $this->assertSame('number_answer', getCustomFieldValueKey('Number'));
        $this->assertSame('date_answer', getCustomFieldValueKey('Date'));
        $this->assertSame('boolean_answer', getCustomFieldValueKey('Switch'));
        $this->assertSame('date_time_answer', getCustomFieldValueKey('DateTime'));
        $this->assertSame('time_answer', getCustomFieldValueKey('Time'));
    }

    public function test_pdf_logo_attrs_fits_box_keeping_ratio(): void
    {
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
        $this->assertSame('width="60" height="60"', pdf_logo_attrs($png));
        $this->assertSame('width="10" height="10"', pdf_logo_attrs($png, 10, 10));
        $this->assertSame('height="60"', pdf_logo_attrs('garbage'));
        $this->assertSame('height="40"', pdf_logo_attrs('data:image/png;base64,AAAA', 100, 40));
    }

    public function test_format_money_pdf_uses_currency_and_minor_units(): void
    {
        $c = new Currency(['symbol' => 'Rs', 'precision' => 2, 'thousand_separator' => ',', 'decimal_separator' => '.', 'swap_currency_symbol' => false]);
        $out = format_money_pdf(123456789, $c);
        $this->assertStringContainsString('1,234,567.89', $out);
        $this->assertStringStartsWith('<span', $out);
        $c->swap_currency_symbol = true;
        $this->assertStringEndsWith('</span>', format_money_pdf(100, $c));
        $this->assertStringStartsWith('1.00', format_money_pdf(100, $c));
    }

    public function test_clean_slug_dedupes_with_suffix(): void
    {
        $this->assertSame('CUSTOM_CUSTOMER_MY_FIELD', clean_slug('Customer', 'My Field'));
        $base = ['company_id' => 1, 'type' => 'Input', 'model_type' => 'Customer', 'label' => 'x', 'order' => 1];
        $this->row('custom_fields', $base + ['name' => 'a', 'slug' => 'CUSTOM_CUSTOMER_MY_FIELD']);
        $this->assertSame('CUSTOM_CUSTOMER_MY_FIELD_1', clean_slug('Customer', 'My Field'));
        $this->row('custom_fields', $base + ['name' => 'b', 'slug' => 'CUSTOM_CUSTOMER_MY_FIELD_1']);
        $this->assertSame('CUSTOM_CUSTOMER_MY_FIELD_2', clean_slug('Customer', 'My Field'));
    }

    public function test_get_page_title_and_set_active_default(): void
    {
        // Not installed: falls back to the default title (used to return null).
        \Storage::fake('local');
        $this->assertSame('TUC Book - Invoicing Platform', get_page_title(1));
        \Storage::disk('local')->put('database_created', '1');
        $this->assertSame('TUC Book - Invoicing Platform', get_page_title(1));
    }

    public function test_date_formatter_list(): void
    {
        $list = DateFormatter::get_list();
        $this->assertCount(8, $list);
        $this->assertSame(date('Y-m-d'), collect($list)->firstWhere('carbon_format_value', 'Y-m-d')['display_date']);
        $this->assertSame('DD/MM/YYYY', collect($list)->firstWhere('carbon_format_value', 'd/m/Y')['moment_format_value']);
    }

    public function test_custom_path_generator_folders(): void
    {
        $g = new CustomPathGenerator();
        foreach ([[Invoice::class, 'Invoices'], [Estimate::class, 'Estimates'], [Payment::class, 'Payments']] as [$cls, $dir]) {
            $m = new Media(['model_type' => $cls]);
            $this->assertSame($dir.'/', $g->getPath($m));
            $this->assertSame($dir.'/conversations/', $g->getPathForConversions($m));
            $this->assertSame($dir.'/responsive-images/', $g->getPathForResponsiveImages($m));
        }
        $m = new Media(['model_type' => 'Other']);
        $m->id = 77;
        $this->assertSame('77/', $g->getPath($m));
    }

    public function test_app_url_generator_served_by_app_only_for_private_s3(): void
    {
        config(['filesystems.disks.priv' => ['driver' => 's3'], 'filesystems.disks.pub' => ['driver' => 's3', 'url' => 'https://cdn'], 'filesystems.disks.loc' => ['driver' => 'local'],
            'media-library.disk_name' => 'loc']);
        $this->assertTrue(AppUrlGenerator::servedByApp('priv'));
        $this->assertFalse(AppUrlGenerator::servedByApp('pub'));
        $this->assertFalse(AppUrlGenerator::servedByApp('loc'));
        $this->assertFalse(AppUrlGenerator::servedByApp('unknown_dynamic_disk'), 'unknown disk falls back to media disk (local)');
        config(['media-library.disk_name' => 'priv']);
        $this->assertTrue(AppUrlGenerator::servedByApp('unknown_dynamic_disk'));
        $this->assertTrue(AppUrlGenerator::servedByApp(null));
    }
}
