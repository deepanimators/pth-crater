<?php

namespace Tests\Unit\Ai;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Modules\AiAssistant\Contracts\AiProvider;
use Modules\AiAssistant\Contracts\AuditSink;
use Modules\AiAssistant\Contracts\OcrProvider;
use Modules\AiAssistant\Services\Providers\FakeOcrProvider;
use Modules\AiAssistant\Services\Providers\FakeProvider;
use Tests\TestCase;

/**
 * sqlite :memory: fixture for the AI module. Never reaches a real model or network: the provider is a FakeProvider,
 * OCR a FakeOcrProvider, audit goes to an in-memory sink (the real audit log needs Postgres), Http refuses stray requests.
 */
abstract class AiTestCase extends TestCase
{
    /** @var FakeProvider */
    protected $provider;

    /** @var FakeOcrProvider */
    protected $ocr;

    /** @var MemoryAuditSink */
    protected $audit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'), 'tests must run on sqlite');
        Http::fake(function ($request) {
            throw new \RuntimeException('Real network access is forbidden in tests: '.$request->url());
        });

        config(['ai.notice_version' => 'v1', 'ai.kill_switch' => false, 'ai.executors.create_bill_draft' => RecordingExecutor::class]);
        RecordingExecutor::$calls = [];

        Schema::create('companies', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('slug')->nullable();
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('gstin')->nullable();
            $t->string('state_code')->nullable();
            $t->timestamps();
        });
        Schema::create('company_settings', function ($t) {
            $t->id();
            $t->unsignedInteger('company_id')->nullable();
            $t->string('option');
            $t->text('value')->nullable();
            $t->timestamps();
        });
        Schema::create('customers', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('company_id');
            $t->string('name');
            $t->string('gstin')->nullable();
        });
        Schema::create('vendors', function ($t) {
            $t->id();
            $t->unsignedInteger('company_id');
            $t->string('name');
            $t->string('gstin')->nullable();
        });
        Schema::create('items', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('company_id')->nullable();
            $t->string('name');
        });
        Schema::create('invoices', function ($t) {
            $t->increments('id');
            $t->unsignedInteger('company_id');
            $t->unsignedInteger('customer_id')->nullable();
            $t->string('invoice_number');
            $t->date('invoice_date');
            $t->date('due_date')->nullable();
            $t->string('status')->default('SENT');
            $t->string('paid_status')->default('UNPAID');
            $t->bigInteger('total')->default(0);
            $t->bigInteger('due_amount')->default(0);
        });
        Schema::create('accounts', function ($t) {
            $t->id();
            $t->unsignedInteger('company_id');
            $t->string('code');
            $t->string('name');
            $t->string('type');
        });
        Schema::create('journal_entries', function ($t) {
            $t->id();
            $t->unsignedInteger('company_id');
            $t->date('entry_date');
            $t->string('number');
            $t->text('memo')->nullable();
            $t->string('source_type')->nullable();
            $t->string('status')->default('posted');
        });
        Schema::create('journal_lines', function ($t) {
            $t->id();
            $t->unsignedBigInteger('journal_entry_id');
            $t->unsignedInteger('company_id');
            $t->unsignedBigInteger('account_id');
            $t->bigInteger('debit')->default(0);
            $t->bigInteger('credit')->default(0);
        });
        Schema::create('tds_sections', function ($t) {
            $t->id();
            $t->unsignedInteger('company_id');
            $t->string('code');
            $t->string('description');
            $t->unsignedInteger('rate_individual_bp');
            $t->unsignedInteger('rate_other_bp');
            $t->unsignedInteger('rate_no_pan_bp')->default(2000);
            $t->bigInteger('threshold_single')->default(0);
            $t->bigInteger('threshold_annual')->default(0);
            $t->boolean('is_active')->default(true);
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
        });

        (include_once base_path('Modules/AiAssistant/Database/Migrations/2026_12_27_100000_create_ai_assistant_tables.php'));
        (new \CreateAiAssistantTables())->up();

        DB::table('companies')->insert([['id' => 1, 'name' => 'Alpha Traders'], ['id' => 2, 'name' => 'Beta Foods']]);

        $this->provider = new FakeProvider();
        $this->ocr = new FakeOcrProvider();
        $this->audit = new MemoryAuditSink();
        $this->app->instance(AiProvider::class, $this->provider);
        $this->app->instance(OcrProvider::class, $this->ocr);
        $this->app->instance(AuditSink::class, $this->audit);
    }

    protected function enable(int $company, int $limit = 100000): void
    {
        DB::table('ai_settings')->updateOrInsert(['company_id' => $company], [
            'enabled' => true, 'kill_switch' => false, 'monthly_token_limit' => $limit, 'consent_version' => 'v1', 'consent_user_id' => 1,
            'consent_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function customer(int $company, string $name): int
    {
        return DB::table('customers')->insertGetId(['company_id' => $company, 'name' => $name]);
    }

    protected function invoice(int $company, int $customer, string $number, int $total, ?int $due = null, string $date = '2026-03-01'): int
    {
        return DB::table('invoices')->insertGetId([
            'company_id' => $company, 'customer_id' => $customer, 'invoice_number' => $number, 'invoice_date' => $date,
            'total' => $total, 'due_amount' => $due ?? $total,
        ]);
    }
}
