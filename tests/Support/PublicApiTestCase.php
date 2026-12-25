<?php

namespace Tests\Support;

use Crater\Models\Company;
use Crater\Models\Customer;
use Crater\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\PublicApi\Models\ApiKey;
use Modules\PublicApi\Support\Ssrf;
use Modules\PublicApi\Support\WebhookDispatcher;
use Tests\TestCase;

/**
 * Base for the public API tests. sqlite :memory: ONLY (asserted) — never a real database.
 * The full migration set cannot run on sqlite (Postgres-only ledger/audit DDL), so every migration is run
 * tolerantly: the four Postgres-only ones fail and are skipped, which leaves all tables the API touches.
 */
abstract class PublicApiTestCase extends TestCase
{
    protected $companyA;
    protected $companyB;
    protected $ownerA;
    protected $ownerB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'), 'public API tests must run on sqlite');
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->app->forgetInstance('encrypter');
        config(['marketplace.grandfathered_company_ids' => [1, 2]]);

        self::migrateTolerant();
        WebhookDispatcher::forgetState();
        Ssrf::$resolver = function ($host) {
            return ['93.184.216.34']; // a public address, never a real lookup
        };

        DB::table('currencies')->insert(['id' => 1, 'name' => 'Indian Rupee', 'code' => 'INR', 'symbol' => 'Rs', 'precision' => 2,
            'thousand_separator' => ',', 'decimal_separator' => '.', 'created_at' => now(), 'updated_at' => now()]);

        [$this->companyA, $this->ownerA] = $this->tenant('A');
        [$this->companyB, $this->ownerB] = $this->tenant('B');
    }

    protected function tearDown(): void
    {
        Ssrf::$resolver = null;
        parent::tearDown();
    }

    public static function migrateTolerant(): void
    {
        $files = array_merge(glob(database_path('migrations/*.php')), glob(base_path('Modules/PublicApi/Database/Migrations/*.php')));
        usort($files, function ($a, $b) {
            return strcmp(basename($a), basename($b));
        });

        foreach ($files as $file) {
            try {
                $migration = require_once $file;
                if (! is_object($migration)) {
                    $class = str_replace(' ', '', ucwords(str_replace('_', ' ', preg_replace('/^\d+_\d+_\d+_\d+_/', '', basename($file, '.php')))));
                    $migration = new $class();
                }
                $migration->up();
            } catch (\Throwable $e) {
                // Postgres-only DDL (ledger / audit triggers) — not needed by the public API
            }
        }
    }

    protected function tenant(string $label): array
    {
        $owner = User::create(['name' => "Owner $label", 'email' => strtolower($label).'-owner@example.test', 'role' => 'super admin', 'password' => 'secret-pass-1']);
        $company = Company::create(['name' => "Company $label", 'slug' => 'company-'.strtolower($label), 'owner_id' => $owner->id]);
        $owner->companies()->attach($company->id);

        return [$company, $owner];
    }

    /** @return array{0:string,1:ApiKey} plaintext token + row */
    protected function makeKey(Company $company, array $scopes, array $attrs = []): array
    {
        [$token, $prefix] = ApiKey::generateToken();
        $key = ApiKey::create(array_merge([
            'company_id' => $company->id, 'name' => 'test key', 'prefix' => $prefix, 'key_hash' => ApiKey::hashToken($token),
            'scopes' => json_encode($scopes), 'rate_limit_per_minute' => 120, 'created_by' => $company->owner_id,
        ], $attrs));

        return [$token, $key];
    }

    protected function allReadScopes(): array
    {
        return ['customers:read', 'items:read', 'invoices:read', 'estimates:read', 'payments:read', 'expenses:read'];
    }

    protected function customerFor(Company $company, string $name): Customer
    {
        return Customer::create(['name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@example.test', 'company_id' => $company->id, 'currency_id' => 1, 'creator_id' => $company->owner_id]);
    }

    protected function invoiceFor(Company $company, Customer $customer, string $number): int
    {
        return (int) DB::table('invoices')->insertGetId([
            'invoice_date' => '2026-12-01', 'due_date' => '2026-12-31', 'invoice_number' => $number, 'status' => 'SENT', 'paid_status' => 'UNPAID',
            'sub_total' => 10000, 'total' => 11800, 'tax' => 1800, 'due_amount' => 11800, 'discount' => 0, 'discount_val' => 0, 'discount_type' => 'fixed', 'tax_per_item' => 'NO', 'discount_per_item' => 'NO',
            'unique_hash' => 'h'.$number.$company->id, 'company_id' => $company->id, 'customer_id' => $customer->id, 'currency_id' => 1,
            'exchange_rate' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
    }
}
