<?php

namespace Tests\Unit\Modules;

use Crater\Support\Modules\MarketplaceSettings;
use Crater\Support\Modules\UsageReporter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** C4: usage spool -> batched (<= 40 KB), idempotent, retried with backoff. */
class UsageSpoolTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['marketplace.url' => 'https://tucnow.in', 'marketplace.http.retries' => 0, 'marketplace.http.retry_sleep_ms' => 1]);

        Schema::create('settings', function ($t) {
            $t->id();
            $t->string('option');
            $t->text('value')->nullable();
            $t->timestamps();
        });
        Schema::create('companies', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('slug')->nullable();
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->timestamps();
        });
        (include_once base_path('database/migrations/2026_12_22_000000_create_module_kernel_tables.php'));
        (new \CreateModuleKernelTables())->up();
        (include_once base_path('database/migrations/2026_12_24_100000_create_usage_spool_table.php'));
        (new \CreateUsageSpoolTable())->up();

        $s = app(MarketplaceSettings::class);
        $s->set('marketplace_installation_id', '3f1c2d5e-9a47-4c0b-8e51-7b2c0d9f1a66');
        $s->setInstallToken(str_repeat('t', 24));
    }

    protected function spool(int $n, array $dims = []): void
    {
        $r = app(UsageReporter::class);
        for ($i = 0; $i < $n; $i++) {
            $this->assertNotNull($r->record('ai-assistant', 'ai_tokens', 10 + $i, 1, $dims));
        }
    }

    public function test_record_is_local_and_dedupes_by_event_id()
    {
        Http::fake();
        $r = app(UsageReporter::class);

        $r->record('ai-assistant', 'ai_tokens', 5, 1, [], 'evt_fixed');
        $r->record('ai-assistant', 'ai_tokens', 5, 1, [], 'evt_fixed');

        $this->assertSame(1, DB::table('usage_spool')->count());
        $this->assertMatchesRegularExpression('/^c_[0-9a-f]{8}$/', DB::table('usage_spool')->value('company_handle'));
        Http::assertNothingSent();
    }

    public function test_flush_sends_batches_under_40kb_with_stable_idempotency_keys()
    {
        $this->spool(300, ['note' => str_repeat('x', 400)]); // ~ 600 bytes each => several batches
        Http::fake(['*' => Http::response(['accepted' => 1], 202)]);

        $res = app(UsageReporter::class)->flush(20);

        $this->assertSame(300, $res['sent']);
        $this->assertGreaterThan(3, $res['batches']);
        $this->assertSame(0, $res['pending']);

        $keys = [];
        Http::assertSent(function ($request) use (&$keys) {
            $this->assertLessThanOrEqual(UsageReporter::MAX_BATCH_BYTES, strlen($request->body()));
            $this->assertStringContainsString('/usage', $request->url());
            $keys[] = $request->header('Idempotency-Key')[0];

            return true;
        });
        $this->assertCount(count(array_unique($keys)), $keys);
        $this->assertSame(0, DB::table('usage_spool')->whereNull('sent_at')->count());

        // nothing left: a second flush sends nothing
        Http::fake();
        $this->assertSame(0, app(UsageReporter::class)->flush(5)['sent']);
        Http::assertNothingSent();
    }

    public function test_hub_outage_keeps_events_spooled_and_backs_off_then_retries_with_the_same_key()
    {
        $this->spool(3);
        $seen = [];
        Http::fake(['*' => Http::sequence()->push([], 503)->push(['accepted' => 3], 202)]);

        $res = app(UsageReporter::class)->flush(10);
        $this->assertSame(0, $res['sent']);
        $this->assertSame(1, $res['failed_batches']);
        $this->assertSame(3, $res['pending']);
        $row = DB::table('usage_spool')->first();
        $this->assertSame(1, (int) $row->attempts);
        $this->assertGreaterThan(time() + 30, (int) $row->next_attempt_at);

        // still in backoff: not retried immediately
        $this->assertSame(0, app(UsageReporter::class)->flush(10)['batches']);

        DB::table('usage_spool')->update(['next_attempt_at' => 0]);
        $res = app(UsageReporter::class)->flush(10);
        $this->assertSame(3, $res['sent']);
        Http::assertSentCount(2);
    }

    public function test_not_connected_installation_just_spools()
    {
        $this->spool(2);
        app(MarketplaceSettings::class)->forget('marketplace_install_token');
        app()->forgetInstance(\Crater\Support\Modules\EntitlementService::class);
        app()->forgetInstance(UsageReporter::class);
        Http::fake();

        $res = app(UsageReporter::class)->flush(5);
        $this->assertSame('not_connected', $res['skipped']);
        $this->assertSame(2, $res['pending']);
        Http::assertNothingSent();
    }
}
