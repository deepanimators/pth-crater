<?php

namespace Tests\Feature\ServiceApi;

use Crater\Models\ServiceApiKey;
use Crater\Services\Accounting\ChartOfAccountsSeeder;
use Crater\Services\ServiceApi\KeyManager;
use Crater\Support\Gst\Gstin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Base of the service-API feature tests. They run against the Neon TEST branch or a LOCAL loopback Postgres ONLY (see CLAUDE.md "Database rules"):
 * the class refuses to run on anything but a pgsql connection whose host is not production, and skips on sqlite so the
 * default `phpunit` run stays hermetic. One throw-away company (+ owner, tax types, chart of accounts) is created per
 * test class and removed afterwards.
 */
abstract class ServiceApiTestCase extends TestCase
{
    /** @var int|null */
    protected static $companyId;

    /** @var int|null */
    protected static $ownerId;

    /** @var string */
    protected static $gstin;

    /** @var int */
    protected static $inr;

    /** @var bool set once the TEST-branch host check passed (config() is gone in tearDownAfterClass) */
    protected static $hostVerified = false;

    /** @var array token strings by purpose */
    protected $keys = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'pgsql') {
            $this->markTestSkipped('Service API feature tests need the Neon TEST branch (run through the TEST-branch runner).');
        }

        $host = (string) config('database.connections.pgsql.host');
        $this->assertStringNotContainsString('patient-art', $host, 'REFUSING to run against the production database');
        $this->assertTrue(
            strpos($host, 'ancient-cloud') !== false || in_array($host, ['127.0.0.1', 'localhost', '::1'], true),
            'REFUSING: neither the Neon TEST branch nor a local throw-away Postgres'
        );

        static::$hostVerified = true;

        config(['service_api.enabled' => true, 'service_api.rate_limit' => 1000, 'service_api.pdf_link.secret' => 'feature-test-signing-secret',
            // on a fresh local database the throw-away company gets id 1 or 2, which production grandfathers into every module
            'marketplace.grandfathered_company_ids' => []]);

        if (! static::$companyId) {
            static::buildCompany();
        }

        $this->keys['all'] = $this->makeKey(config('service_api.scopes'));
    }

    public static function tearDownAfterClass(): void
    {
        if (static::$companyId && static::$hostVerified) {
            // the application of the last test is gone by now: boot one so the DB facade works for the cleanup
            $app = require __DIR__.'/../../../bootstrap/app.php';
            $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
            static::dropCompany();
        }

        static::$companyId = null;
        parent::tearDownAfterClass();
    }

    // ------------------------------------------------------------------ fixture

    protected static function buildCompany(): void
    {
        $first14 = '33AABCT1234F1Z';
        static::$gstin = $first14.Gstin::checkChar($first14);

        static::$ownerId = DB::table('users')->insertGetId([
            'name' => 'Service API test owner', 'email' => 'svc-test-owner-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => bcrypt('x'), 'role' => 'admin', 'created_at' => now(), 'updated_at' => now(),
        ]);
        static::$companyId = DB::table('companies')->insertGetId([
            'name' => 'Service API Test Co', 'owner_id' => static::$ownerId, 'gstin' => static::$gstin, 'state_code' => '33',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('user_company')->insert(['user_id' => static::$ownerId, 'company_id' => static::$companyId]);
        DB::table('addresses')->insert(['name' => 'Service API Test Co', 'address_street_1' => '1 Test Road', 'city' => 'Chennai', 'state' => 'Tamil Nadu', 'zip' => '600001',
            'type' => 'billing', 'company_id' => static::$companyId, 'created_at' => now(), 'updated_at' => now()]);

        static::$inr = (int) (DB::table('currencies')->where('code', 'INR')->value('id') ?: DB::table('currencies')->insertGetId([
            'name' => 'Indian Rupee', 'code' => 'INR', 'symbol' => 'Rs', 'precision' => 2, 'thousand_separator' => ',', 'decimal_separator' => '.',
            'swap_currency_symbol' => false, 'created_at' => now(), 'updated_at' => now(),
        ]));

        $settings = [
            'currency' => (string) static::$inr,
            'accounting_enabled' => 'YES',
            'language' => 'en',
            'carbon_date_format' => 'Y/m/d',
            'invoice_template' => 'invoice1',
            'invoice_number_format' => '{{SERIES:INV}}{{DELIMITER:-}}{{SEQUENCE:6}}{{DELIMITER:/}}{{DATE_FORMAT:m}}{{DELIMITER:/}}{{DATE_FORMAT:Y}}',
            'bill_of_supply_number_format' => '{{SERIES:BOS}}{{DELIMITER:-}}{{SEQUENCE:6}}{{DELIMITER:/}}{{DATE_FORMAT:m}}{{DELIMITER:/}}{{DATE_FORMAT:Y}}',
            'payment_number_format' => '{{SERIES:PAY}}{{DELIMITER:-}}{{SEQUENCE:6}}',
            'gst_numbers' => static::$gstin,
        ];
        foreach ($settings as $option => $value) {
            DB::table('company_settings')->insert(['option' => $option, 'value' => $value, 'company_id' => static::$companyId, 'created_at' => now(), 'updated_at' => now()]);
        }

        foreach ([['CGST', 9], ['SGST', 9], ['IGST', 18], ['CGST', 2.5], ['SGST', 2.5], ['IGST', 5]] as [$name, $percent]) {
            DB::table('tax_types')->insert(['name' => $name.' '.$percent.'%', 'percent' => $percent, 'compound_tax' => 0, 'collective_tax' => 0,
                'company_id' => static::$companyId, 'type' => 'GENERAL', 'created_at' => now(), 'updated_at' => now()]);
        }

        app(ChartOfAccountsSeeder::class)->seed(static::$companyId);
    }

    protected static function dropCompany(): void
    {
        $id = static::$companyId;

        $tables = array_map(function ($r) {
            return $r->table_name;
        }, DB::select("select table_name from information_schema.columns where table_schema = 'public' and column_name = 'company_id'"));

        // journal lines hang off entries, which cascade; the rest is plain company_id data (FK order resolved by retrying)
        for ($pass = 0; $pass < 4; $pass++) {
            $left = [];
            foreach ($tables as $t) {
                if ($t === 'companies') {
                    continue;
                }
                try {
                    DB::table($t)->where('company_id', $id)->delete();
                } catch (\Throwable $e) {
                    $left[] = $t;
                }
            }
            $tables = $left;
            if (! $left) {
                break;
            }
        }

        DB::table('user_company')->where('company_id', $id)->delete();
        $serviceUsers = DB::table('users')->where('email', 'like', 'service+company'.$id.'@%')->pluck('id');
        DB::table('user_company')->whereIn('user_id', $serviceUsers)->delete();
        DB::table('personal_access_tokens')->whereIn('tokenable_id', $serviceUsers)->delete();
        try {
            DB::table('companies')->where('id', $id)->delete();
        } catch (\Throwable $e) {
        }
        DB::table('users')->whereIn('id', $serviceUsers->all())->delete();
        DB::table('users')->where('id', static::$ownerId)->delete();
    }

    // ------------------------------------------------------------------ helpers

    protected function makeKey(array $scopes, ?\DateTimeInterface $expires = null, ?int $company = null): string
    {
        return app(KeyManager::class)->create($company ?: static::$companyId, 'test', $scopes, $expires)['token'];
    }

    protected function keyModel(string $token): ServiceApiKey
    {
        return ServiceApiKey::where('key_prefix', KeyManager::parse($token)['prefix'])->firstOrFail();
    }

    /** @return \Illuminate\Testing\TestResponse */
    protected function api(string $method, string $uri, array $body = [], ?string $token = 'all', array $headers = [])
    {
        $token = $token === 'all' ? $this->keys['all'] : $token;
        $h = $headers + ($token ? ['Authorization' => 'Bearer '.$token] : []);
        if (strtoupper($method) === 'POST' && ! array_key_exists('Idempotency-Key', $h)) {
            $h['Idempotency-Key'] = 'k-'.bin2hex(random_bytes(8));
        }

        return $this->json($method, $uri, $body, array_filter($h, function ($v) {
            return $v !== null;
        }));
    }

    protected function ref(string $prefix = 'hub:order:T'): string
    {
        return $prefix.'-'.bin2hex(random_bytes(5));
    }

    protected function customer(string $docType = 'INVOICE', array $over = []): string
    {
        $ref = $this->ref('hub:customer:');
        $this->api('PUT', '/api/v1/service/customers/by-ref/'.$ref, $over + [
            'name' => 'Acme Buyer', 'email' => 'buyer@example.test', 'document_type' => $docType, 'currency' => 'INR',
            'state_code' => '33', 'billing' => ['address_1' => '5 Buyer St', 'city' => 'Chennai', 'state' => 'Tamil Nadu', 'zip' => '600002', 'country_code' => 'IN'],
        ])->assertSuccessful();

        return $ref;
    }

    protected function invoiceBody(string $customerRef, array $over = [], int $price = 100000, int $rate = 1800, string $pos = '33'): array
    {
        $tax = intdiv($price * $rate, 10000);
        $half = intdiv($tax, 2);
        $taxes = $pos === '33'
            ? [['kind' => 'CGST', 'rate_bp' => intdiv($rate, 2), 'amount' => $half], ['kind' => 'SGST', 'rate_bp' => intdiv($rate, 2), 'amount' => $half]]
            : [['kind' => 'IGST', 'rate_bp' => $rate, 'amount' => $tax]];

        return $over + [
            'external_ref' => $this->ref(), 'customer_ref' => $customerRef, 'invoice_date' => now('Asia/Kolkata')->toDateString(),
            'currency' => 'INR', 'place_of_supply' => $pos, 'reverse_charge' => false,
            'items' => [['name' => 'TUC Book Pro (monthly)', 'sac_hsn' => '998314', 'quantity' => 1, 'unit_price' => $price, 'tax_rate_bp' => $rate]],
            'taxes' => $taxes, 'sub_total' => $price, 'tax_total' => $tax, 'total' => $price + $tax,
        ];
    }

    protected function paid(int $amount, string $gw = null): array
    {
        return ['amount' => $amount, 'method' => 'razorpay', 'gateway_payment_id' => $gw ?: 'pay_'.bin2hex(random_bytes(6)), 'paid_at' => now()->toIso8601String()];
    }

    protected function postedFor(string $type, int $id): int
    {
        // PostingQueue hooks Kernel::terminate once per PROCESS (static flag) and the test app is rebuilt per test, so
        // run the post-response flush by hand, exactly what terminate() does in production.
        \Crater\Services\Accounting\PostingQueue::flush();

        return DB::table('journal_entries')->where('company_id', static::$companyId)->where('source_type', $type)->where('source_id', $id)->count();
    }

    protected function paidInvoice(int $price = 100000): array
    {
        $cust = $this->customer();
        $body = $this->invoiceBody($cust, [], $price);
        $body['paid'] = $this->paid($body['total']);
        $inv = $this->api('POST', '/api/v1/service/invoices', $body)->assertStatus(201);

        return [$body, $inv->json()];
    }

    protected function refundBody(string $invoiceRef, int $amount, ?int $refund = null, array $over = []): array
    {
        return $over + [
            'external_ref' => $this->ref('hub:refund:'), 'invoice_ref' => $invoiceRef, 'amount' => $amount, 'reason_code' => 'SERVICE_CANCELLED', 'reason' => 'Customer cancelled',
            'refund' => ['amount' => $refund ?? $amount, 'method' => 'razorpay', 'gateway_refund_id' => 'rfnd_'.bin2hex(random_bytes(5)), 'refunded_at' => now()->toIso8601String()],
        ];
    }
}
