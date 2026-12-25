<?php

namespace Tests\Unit\Modules\Enterprise;

use Crater\Services\Accounting\AccountResolver;
use Crater\Support\Modules\EntitlementService;
use Crater\Support\Modules\MarketplaceClient;
use Crater\Support\Modules\MarketplaceSettings;
use Crater\Support\Modules\ModuleRegistry;
use Crater\Support\Modules\LicenseVerifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Shared fixture for the Tally import / Payment links / Approvals tests: a hand-built sqlite :memory: schema
 * (no production database, no full migration chain, no network), two licensed tenants (companies 1 and 2 are
 * grandfathered) and one unlicensed tenant (3). Audit rows need Postgres, so auditing is switched off; each
 * module keeps its own trail tables, which the tests assert instead.
 */
abstract class EnterpriseTestCase extends TestCase
{
    protected $ledgerIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'), 'tests must run on sqlite');
        // never let a test reach a real SMTP server, whatever the local .env says
        config(['mail.default' => 'array', 'mail.driver' => 'array']);
        \Illuminate\Support\Facades\Mail::fake();
        config(['marketplace.grandfathered_company_ids' => [1, 2], 'marketplace.allow_local_grants' => false]);
        putenv('AUDIT_ENABLED=false');
        $_ENV['AUDIT_ENABLED'] = 'false';

        $this->schema();

        foreach ([MarketplaceSettings::class, EntitlementService::class, MarketplaceClient::class, LicenseVerifier::class, ModuleRegistry::class] as $class) {
            $this->app->forgetInstance($class);
        }
        AccountResolver::flush();
    }

    protected function tearDown(): void
    {
        putenv('AUDIT_ENABLED');
        unset($_ENV['AUDIT_ENABLED']);
        parent::tearDown();
    }

    protected function migrateModule(string $module, string $file, string $class): void
    {
        require_once base_path("Modules/$module/Database/Migrations/$file");
        (new $class())->up();
    }

    protected function schema(): void
    {
        Schema::create('settings', function ($t) {
            $t->id();
            $t->string('option');
            $t->text('value')->nullable();
            $t->timestamps();
        });
        Schema::create('companies', function ($t) {
            $t->increments('id');
            $t->string('name')->nullable();
            $t->string('slug')->nullable();
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->timestamps();
        });
        require_once base_path('database/migrations/2026_12_22_000000_create_module_kernel_tables.php');
        (new \CreateModuleKernelTables())->up();

        Schema::create('company_settings', function ($t) {
            $t->increments('id');
            $t->string('option');
            $t->text('value')->nullable();
            $t->integer('company_id')->nullable();
            $t->timestamps();
        });
        Schema::create('currencies', function ($t) {
            $t->increments('id');
            $t->string('name')->nullable();
            $t->timestamps();
        });
        // Bouncer tables (authorize() consults them even when empty)
        Schema::create('abilities', function ($t) {
            $t->increments('id');
            $t->string('name');
            $t->string('title')->nullable();
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->string('entity_type')->nullable();
            $t->boolean('only_owned')->default(false);
            $t->text('options')->nullable();
            $t->integer('scope')->nullable();
            $t->timestamps();
        });
        Schema::create('roles', function ($t) {
            $t->increments('id');
            $t->string('name');
            $t->string('title')->nullable();
            $t->unsignedInteger('level')->nullable();
            $t->integer('scope')->nullable();
            $t->timestamps();
        });
        Schema::create('assigned_roles', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('role_id');
            $t->unsignedBigInteger('entity_id');
            $t->string('entity_type');
            $t->unsignedBigInteger('restricted_to_id')->nullable();
            $t->string('restricted_to_type')->nullable();
            $t->integer('scope')->nullable();
        });
        Schema::create('permissions', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('ability_id');
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->string('entity_type')->nullable();
            $t->boolean('forbidden')->default(false);
            $t->integer('scope')->nullable();
        });
        Schema::create('users', function ($t) {
            $t->increments('id');
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->string('role')->nullable();
            $t->string('remember_token')->nullable();
            $t->timestamps();
        });
        Schema::create('customers', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('password')->nullable();
            $t->string('remember_token')->nullable();
            $t->string('facebook_id')->nullable();
            $t->string('google_id')->nullable();
            $t->string('github_id')->nullable();
            $t->string('contact_name')->nullable();
            $t->string('company_name')->nullable();
            $t->string('website')->nullable();
            $t->boolean('enable_portal')->nullable();
            $t->string('document_type', 20)->default('INVOICE');
            $t->string('gstin', 15)->nullable();
            $t->string('state_code', 2)->nullable();
            $t->string('gst_treatment', 20)->nullable();
            $t->integer('creator_id')->nullable();
            $t->timestamp('anonymised_at')->nullable();
            $t->timestamps();
        });
        Schema::create('vendors', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->string('name');
            $t->string('contact_name')->nullable();
            $t->string('company_name')->nullable();
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('website')->nullable();
            $t->string('gstin', 20)->nullable();
            $t->string('pan', 20)->nullable();
            $t->integer('currency_id')->nullable();
            $t->integer('payment_terms_days')->default(30);
            $t->bigInteger('opening_balance')->default(0);
            $t->date('opening_balance_date')->nullable();
            $t->boolean('is_active')->default(true);
            $t->text('notes')->nullable();
            $t->integer('creator_id')->nullable();
            $t->timestamps();
        });
        Schema::create('units', function ($t) {
            $t->increments('id');
            $t->string('name');
            $t->integer('company_id')->nullable();
            $t->timestamps();
        });
        Schema::create('items', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->string('name');
            $t->text('description')->nullable();
            $t->bigInteger('price')->default(0);
            $t->integer('unit_id')->nullable();
            $t->integer('creator_id')->nullable();
            $t->string('hsn_sac', 10)->nullable();
            $t->decimal('gst_rate', 5, 2)->nullable();
            $t->timestamps();
        });
        Schema::create('accounts', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedInteger('company_id');
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('code', 20);
            $t->string('name');
            $t->string('type', 20);
            $t->string('subtype', 40)->nullable();
            $t->boolean('is_system')->default(false);
            $t->boolean('is_active')->default(true);
            $t->text('description')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'code']);
        });
        Schema::create('journal_entries', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedInteger('company_id');
            $t->date('entry_date');
            $t->string('number', 30);
            $t->text('memo')->nullable();
            $t->string('source_type', 30)->nullable();
            $t->unsignedBigInteger('source_id')->nullable();
            $t->string('status', 10)->default('posted');
            $t->unsignedBigInteger('reverses_entry_id')->nullable();
            $t->unsignedInteger('creator_id')->nullable();
            $t->bigInteger('total_debit')->default(0);
            $t->bigInteger('total_credit')->default(0);
            $t->timestamps();
            $t->unique(['company_id', 'number']);
        });
        Schema::create('journal_lines', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('journal_entry_id');
            $t->unsignedInteger('company_id');
            $t->unsignedBigInteger('account_id');
            $t->bigInteger('debit')->default(0);
            $t->bigInteger('credit')->default(0);
            $t->text('memo')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->smallInteger('line_no')->default(1);
            $t->timestamps();
        });

        foreach ([1, 2, 3] as $id) {
            DB::table('companies')->insert(['id' => $id, 'name' => 'Company '.$id, 'owner_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('users')->insert(['id' => $id, 'name' => 'Owner '.$id, 'email' => "owner$id@example.test", 'role' => 'super admin', 'created_at' => now(), 'updated_at' => now()]);
            foreach ([['1100', 'Cash', 'asset'], ['1110', 'Bank', 'asset'], ['1200', 'Accounts Receivable', 'asset'], ['2100', 'Accounts Payable', 'liability'],
                ['3900', 'Opening Balance Equity', 'equity'], ['4100', 'Sales', 'income'], ['4950', 'Rounding', 'income'], ['5900', 'General Expense', 'expense']] as [$code, $name, $type]) {
                $this->ledgerIds[$id][$code] = DB::table('accounts')->insertGetId(['company_id' => $id, 'code' => $code, 'name' => $name, 'type' => $type, 'is_system' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    /** Request as the owner of a company (header `company` + acting user). */
    protected function asOwner(int $companyId)
    {
        return $this->actingAs(\Crater\Models\User::find($companyId))->withHeaders(['company' => (string) $companyId]);
    }

    protected function balanceOf(int $companyId): array
    {
        // join: sqlite fixtures have no ON DELETE CASCADE, so lines of replaced entries would linger
        $row = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.company_id', $companyId)->selectRaw('sum(journal_lines.debit) d, sum(journal_lines.credit) c')->first();

        return [(int) $row->d, (int) $row->c];
    }

    /**
     * Journal entries that are still in force: posted, not themselves a reversal, and not cancelled by a posted reversal.
     * The ledger keeps history (a repost posts a reversal instead of deleting), so raw row counts include cancelled entries.
     */
    protected function liveJournal(int $company = 1)
    {
        return DB::table('journal_entries')
            ->where('company_id', $company)
            ->where('status', 'posted')
            ->whereNull('reverses_entry_id')
            ->whereNotIn('id', DB::table('journal_entries')->where('status', 'posted')->whereNotNull('reverses_entry_id')->select('reverses_entry_id'));
    }
}
