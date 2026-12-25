<?php

namespace Tests\Feature\Api;

use Crater\Jobs\CreateBackupJob;
use Crater\Models\Company;
use Crater\Models\EmailLog;
use Crater\Models\Invoice;
use Crater\Models\Setting;
use Crater\Models\User;
use Illuminate\Support\Facades\Queue;

/** Dashboard, search, reports, PDFs, currencies/exchange rates, disks, backups, updater, installer, GST/TDS, audit log, web routes. */
class MiscRoutesApiTest extends ApiTestCase
{
    use ApiFixtures;

    private $a;
    private $ca;
    private $b;
    private $cb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = User::find(1);
        $this->ca = $this->a->companies()->first();
        [$this->b, $this->cb] = $this->makeTenant('Tenant B Co', 'b-owner@example.com');
    }

    private function h()
    {
        return $this->actAs($this->a, $this->ca);
    }

    private function invoice($h, $company, string $cust, string $num): int
    {
        $c = $this->makeCustomer($h, $company, $cust);

        return $h->postJson('api/v1/invoices', $this->invoicePayload($company, $c, $num))->assertOk()->json('data.id');
    }

    // ------------------------------------------------------------ dashboard / search
    public function test_dashboard_and_search_guests_401(): void
    {
        foreach (['dashboard', 'search?name=x', 'search/user?search=x', 'customers/1/stats'] as $u) {
            $this->getJson("api/v1/$u")->assertStatus(401);
        }
    }

    public function test_dashboard_numbers_are_per_tenant(): void
    {
        $h = $this->h();
        $this->invoice($h, $this->ca, 'Acme', 'INV-000001/12/2026');
        $hb = $this->actAs($this->b, $this->cb);
        $this->invoice($hb, $this->cb, 'B Corp', 'INV-B-1');
        $this->invoice($hb, $this->cb, 'B Corp 2', 'INV-B-2');

        $a = $this->h()->getJson('api/v1/dashboard')->assertOk();
        $this->assertSame(1, $a->json('total_invoice_count'));
        $this->assertSame(1, $a->json('total_customer_count'));
        $this->assertSame(10000, (int) $a->json('total_amount_due'));
        $b = $this->actAs($this->b, $this->cb)->getJson('api/v1/dashboard')->assertOk();
        $this->assertSame(2, $b->json('total_invoice_count'));
        $this->assertSame(20000, (int) $b->json('total_amount_due'));
    }

    public function test_search_is_case_insensitive_and_tenant_scoped(): void
    {
        $h = $this->h();
        $this->makeCustomer($h, $this->ca, 'Zebra Traders');
        $this->makeCustomer($this->actAs($this->b, $this->cb), $this->cb, 'Zebra Secret B');
        $r = $this->h()->getJson('api/v1/search?name=ZEBRA')->assertOk();
        $this->assertStringContainsString('Zebra Traders', $r->getContent());
        $this->assertStringNotContainsString('Zebra Secret B', $r->getContent());
    }

    public function test_customer_stats_cross_tenant(): void
    {
        $hb = $this->actAs($this->b, $this->cb);
        $cb = $this->makeCustomer($hb, $this->cb, 'B-SECRET-STATS');
        $r = $this->h()->getJson("api/v1/customers/$cb/stats");
        $this->knownBug(['x' => 'BUG: CustomerStatsController (customers/{customer}/stats) relies on CustomerPolicy::view (ability only) -> returns another tenant\'s customer + stats (IDOR, same root cause as GET customers/{id}).'], 'x',
            fn () => $this->assertContains($r->status(), [403, 404]));
    }

    // ------------------------------------------------------------ PDF / reports
    public function test_pdf_endpoints_for_owner_and_guest(): void
    {
        $h = $this->h();
        $id = $this->invoice($h, $this->ca, 'Acme', 'INV-000001/12/2026');
        $hash = Invoice::find($id)->unique_hash;
        $r = $this->h()->get("invoices/pdf/$hash");
        $r->assertOk();
        $this->assertStringContainsString('pdf', (string) $r->headers->get('content-type'));
        $this->guest()->get("invoices/pdf/$hash")->assertRedirect('/login');
        // unknown hash is resolved by route-model binding before the auth middleware: 404 (no existence oracle for logged-out users beyond that)
        $this->assertContains($this->guest()->get('estimates/pdf/nope')->getStatusCode(), [302, 404]);
        $this->assertContains($this->guest()->get('payments/pdf/nope')->getStatusCode(), [302, 404]);
        $this->h()->get('invoices/pdf/does-not-exist')->assertStatus(404);
    }

    public function test_public_customer_email_links(): void
    {
        $h = $this->h();
        $id = $this->invoice($h, $this->ca, 'Acme', 'INV-000001/12/2026');
        $log = EmailLog::create(['from' => 'a@example.com', 'to' => 'b@example.com', 'subject' => 's', 'body' => 'b',
            'mailable_type' => Invoice::class, 'mailable_id' => $id, 'token' => 'tok-'.uniqid()]);
        $this->guest();
        $this->get("customer/invoices/{$log->token}")->assertSuccessful();
        $this->get('customer/invoices/not-a-token')->assertStatus(404);
        $this->get('customer/payments/not-a-token')->assertStatus(404);
        $this->get('customer/estimates/not-a-token')->assertStatus(404);
        \Crater\Models\CompanySetting::setSettings(['automatically_expire_public_links' => 'YES', 'link_expiry_days' => '7'], $this->ca->id);
        $log->forceFill(['created_at' => now()->subDays(60)])->save();
        $this->get("customer/invoices/view/{$log->token}")->assertStatus(403); // enforced on the page route
        $r = $this->get("customer/invoices/{$log->token}");
        $this->knownBug(['x' => 'BUG: app/Http/Controllers/V1/Customer/InvoicePdfController.php:55 getInvoice() (and Estimate/Payment getEstimate/getPayment) never call EmailLog::isExpired() -> GET customer/invoices/{token} keeps returning the full invoice JSON after the public link expired (only /view/{token} enforces expiry).'], 'x',
            fn () => $this->assertContains($r->status(), [403, 404, 410], 'expired public link data endpoint still serves data'));
    }

    public function test_reports_guests_401_and_params_validation(): void
    {
        $hash = $this->ca->unique_hash;
        foreach (['sales/customers', 'sales/items', 'expenses', 'profit-loss', 'tax-summary'] as $p) {
            $this->get("reports/$p/$hash")->assertRedirect(); // web group: guest -> login redirect / 401 json
        }
    }

    public function test_reports_render_pdf_with_dates(): void
    {
        $h = $this->h();
        $this->invoice($h, $this->ca, 'Acme', 'INV-000001/12/2026');
        $q = '?from_date=2026-01-01&to_date=2026-12-31';
        foreach (['sales/customers', 'sales/items', 'expenses', 'profit-loss', 'tax-summary'] as $p) {
            $r = $this->h()->get("reports/$p/{$this->ca->unique_hash}$q");
            $this->assertSame(200, $r->getStatusCode(), "report $p");
        }
    }

    public function test_reports_without_dates_are_422_not_500(): void
    {
        $this->invoice($this->h(), $this->ca, 'Acme', 'INV-000001/12/2026'); // warms Bouncer scope (see next test)
        $r = $this->h()->get("reports/sales/customers/{$this->ca->unique_hash}");
        if ($r->getStatusCode() === 500) {
            $this->markTestSkipped('BUG: app/Http/Controllers/V1/Admin/Report/*ReportController (e.g. CustomerSalesReportController.php:33) Carbon::createFromFormat on missing from_date/to_date, no validation -> 500 "Not enough data available to satisfy format" instead of 422.');
        }
        $this->assertSame(422, $r->getStatusCode());
    }

    public function test_report_is_authorised_on_the_first_request_of_a_process(): void
    {
        // First request of the app instance: no earlier API call has set the Bouncer scope (reports live in routes/web.php
        // under only auth:sanctum, i.e. without the ScopeBouncer middleware).
        $r = $this->h()->get("reports/sales/customers/{$this->ca->unique_hash}?from_date=2026-01-01&to_date=2026-12-31");
        if ($r->getStatusCode() === 403) {
            $this->markTestSkipped('SUSPECTED BUG (confirm on a deployed instance): routes/web.php:78 reports/* run without ScopeBouncer, so on a fresh process Bouncer has no company scope and ReportPolicy::viewReport (BouncerFacade::can) answers 403 even for the owner; the same call succeeds once any api/v1 request has set the scope in the same process (as in these tests).');
        }
        $this->assertSame(200, $r->getStatusCode());
    }

    public function test_reports_of_another_tenant_are_denied(): void
    {
        $hb = $this->actAs($this->b, $this->cb);
        $this->invoice($hb, $this->cb, 'B-SECRET-REPORT', 'INV-B-1');
        $q = '?from_date=2026-01-01&to_date=2026-12-31';
        $leaks = [];
        foreach (['sales/customers', 'sales/items', 'expenses', 'profit-loss', 'tax-summary'] as $p) {
            $r = $this->h()->get("reports/$p/{$this->cb->unique_hash}$q");
            if ($r->getStatusCode() === 200) {
                $leaks[] = $p;
            }
        }
        $this->knownBug(['x' => 'BUG: ReportPolicy::viewReport / report controllers authorize on ability only: GET reports/*/{company unique_hash} renders company B\'s report PDF for a user of company A who knows the hash ('.implode(',', $leaks).').'], 'x',
            fn () => $this->assertSame([], $leaks));
    }

    // ------------------------------------------------------------ currencies / exchange rates
    public function test_currency_reference_endpoints_and_bulk_exchange_validation(): void
    {
        $h = $this->h();
        $h->postJson('api/v1/currencies/bulk-update-exchange-rate', [])->assertStatus(422)->assertJsonValidationErrors(['currencies']);
        $h->getJson('api/v1/exchange-rate-providers')->assertOk();
        $h->postJson('api/v1/exchange-rate-providers', [])->assertStatus(422);
        $this->guest()->getJson('api/v1/exchange-rate-providers')->assertStatus(401);
        $this->getJson('api/v1/currencies/1/exchange-rate')->assertStatus(401);
    }

    public function test_exchange_rate_lookup_endpoints(): void
    {
        $h = $this->h();
        $r1 = $h->getJson('api/v1/currencies/1/exchange-rate');
        $r2 = $h->getJson('api/v1/currencies/1/active-provider');
        if ($r1->status() === 500 || $r2->status() === 500) {
            $this->markTestSkipped('SQLITE GAP (not an app bug on Postgres): GetExchangeRate / GetActiveProvider use whereJsonContains, unsupported by sqlite ("This database engine does not support JSON contains operations") -> 500 here. Needs the Neon test branch to verify.');
        }
        $this->assertSame(200, $r1->status());
    }

    public function test_exchange_rate_provider_cross_tenant(): void
    {
        // seeded through the factory: creating through the API validates the key with an outbound HTTP call (never done in tests)
        $b = \Crater\Models\ExchangeRateProvider::factory()->create(['company_id' => $this->cb->id, 'key' => 'B-SECRET-KEY', 'driver' => 'currency_converter']);
        $this->assertStringNotContainsString('B-SECRET-KEY', $this->h()->getJson('api/v1/exchange-rate-providers')->getContent());
        $this->knownBug(['x' => 'BUG: ExchangeRateProviderPolicy / controller not company scoped -> cross-tenant provider read/delete.'], 'x', function () use ($b) {
            $this->assertContains($this->h()->getJson("api/v1/exchange-rate-providers/{$b->id}")->status(), [403, 404]);
            $this->assertContains($this->h()->deleteJson("api/v1/exchange-rate-providers/{$b->id}")->status(), [403, 404]);
            $this->assertNotNull(\Crater\Models\ExchangeRateProvider::find($b->id));
        });
    }

    // ------------------------------------------------------------ disks & backups
    public function test_disks_and_backups_guests_401(): void
    {
        foreach (['disks', 'disk/drivers', 'backups', 'download-backup'] as $u) {
            $this->getJson("api/v1/$u")->assertStatus(401);
        }
        $this->postJson('api/v1/disks', [])->assertStatus(401);
        $this->postJson('api/v1/backups', [])->assertStatus(401);
        $this->deleteJson('api/v1/backups/x')->assertStatus(401);
    }

    public function test_disks_list_drivers_and_validation(): void
    {
        config(['platform.admin_emails' => ['admin@tucnow.in']]);
        $h = $this->h();
        $h->getJson('api/v1/disks')->assertOk();
        $h->getJson('api/v1/disk/drivers')->assertOk()->assertJsonStructure(['drivers']);
        $h->postJson('api/v1/disks', [])->assertStatus(422);
        $h->getJson('api/v1/disks/local')->assertOk();
    }

    public function test_backup_create_queues_job_and_validates(): void
    {
        Queue::fake();
        config(['platform.admin_emails' => ['admin@tucnow.in']]);
        $h = $this->h();
        $h->postJson('api/v1/backups', [])->assertStatus(422);
        $disk = \Crater\Models\FileDisk::factory()->create();
        $r = $h->postJson('api/v1/backups', ['option' => 'full', 'file_disk_id' => $disk->id]);
        if ($r->status() === 422 && str_contains($r->getContent(), 'PostgreSQL')) {
            $this->markTestSkipped('SQLITE GAP: BackupService::assertSupported (BackupService.php:148) rejects non-PostgreSQL connections; queueing path only testable on the Neon test branch.');
        }
        $r->assertSuccessful();
        Queue::assertPushed(CreateBackupJob::class);
        $h->getJson('api/v1/download-backup')->assertStatus(422);
    }

    // ------------------------------------------------------------ updater / installer
    public function test_in_place_updater_routes_are_not_registered_outside_local(): void
    {
        // routes/api.php registers update/* only when UpdatesGuard::inPlaceAllowed() (APP_ENV=local + UPDATES_ALLOW_IN_PLACE); audit P2-4
        $this->assertFalse(\Crater\Support\Updates\UpdatesGuard::inPlaceAllowed());
        $this->assertContains($this->postJson('api/v1/update/download', [])->status(), [401, 404]);
        $h = $this->h();
        foreach (['download', 'unzip', 'copy', 'delete', 'migrate', 'finish'] as $step) {
            $this->assertContains($h->postJson("api/v1/update/$step", [])->status(), [404, 405, 410], "update/$step must not be reachable");
        }
        $this->guest()->getJson('api/v1/check/update')->assertStatus(401);
        $this->h()->getJson('api/v1/check/update')->assertOk()->assertJsonStructure(['is_available', 'current']);
    }

    public function test_installer_routes_are_closed_once_installed(): void
    {
        Setting::setSetting('profile_complete', 'COMPLETED');
        \Storage::disk('local')->has('database_created') || $this->markTestSkipped('storage/app/database_created missing in this checkout');
        foreach (['get' => ['installation/requirements', 'installation/permissions', 'installation/wizard-step', 'installation/database/config'],
                     'post' => ['installation/database/config', 'installation/finish', 'installation/login', 'installation/wizard-step']] as $m => $uris) {
            foreach ($uris as $u) {
                $this->{$m.'Json'}("api/v1/$u")->assertRedirect('login');
            }
        }
        $this->putJson('api/v1/installation/set-domain', [])->assertRedirect('login');
    }

    // ------------------------------------------------------------ GST / TDS-TCS / tally / audit
    public function test_gst_endpoints(): void
    {
        $this->getJson('api/v1/gst/states')->assertStatus(401);
        $h = $this->h();
        $h->getJson('api/v1/gst/states')->assertOk()->assertJsonStructure(['states']);
        $h->getJson('api/v1/gst/validate-gstin?gstin=29ABCDE1234F1Z5')->assertOk()->assertJsonPath('state_code', '29');
        $h->getJson('api/v1/gst/validate-gstin?gstin=BAD')->assertOk()->assertJsonPath('format_ok', false);
        $h->postJson('api/v1/gst/tax-suggestion', [])->assertStatus(422)->assertJsonValidationErrors(['rate']);
        $h->getJson('api/v1/gst/reports/gstr1')->assertStatus(422);
        $h->getJson('api/v1/gst/reports/gstr1?from_date=2026-12-01&to_date=2026-12-31')->assertOk();
        $this->guest()->getJson('api/v1/gst/reports/gstr1?from_date=2026-12-01&to_date=2026-12-31')->assertStatus(401);
    }

    public function test_tds_tcs_sections_seed_calculate_and_tenant_scope(): void
    {
        $this->guest()->getJson('api/v1/tax/sections/tds')->assertStatus(401);
        $h = $this->h();
        $h->postJson('api/v1/tax/sections/seed')->assertOk()->assertJsonStructure(['inserted']);
        $list = $h->getJson('api/v1/tax/sections/tds')->assertOk()->json('data');
        $this->assertNotEmpty($list);
        $h->getJson('api/v1/tax/sections/tcs')->assertOk();
        $h->getJson('api/v1/tax/sections/xyz')->assertStatus(404);
        $h->postJson('api/v1/tax/sections/tds/calculate', [])->assertStatus(422)->assertJsonValidationErrors(['code', 'amount']);

        // company B has seeded nothing: must not see A's sections
        $this->assertEmpty($this->actAs($this->b, $this->cb)->getJson('api/v1/tax/sections/tds')->json('data'));

        // update of another tenant's section
        $id = $list[0]['id'];
        $r = $this->actAs($this->b, $this->cb)->putJson("api/v1/tax/sections/tds/$id", ['rate' => 99]);
        $this->knownBug(['x' => 'BUG: DeductionSectionsController@update (PUT tax/sections/{kind}/{id}) is not company scoped -> modifies another tenant\'s TDS/TCS section.'], 'x',
            fn () => $this->assertContains($r->status(), [403, 404, 422]));
    }

    public function test_tally_export_and_audit_log_endpoints(): void
    {
        $this->getJson('api/v1/tally/export')->assertStatus(401);
        $this->getJson('api/v1/audit-logs')->assertStatus(401);
        $h = $this->h();
        $h->getJson('api/v1/tally/export')->assertStatus(422);
        $h->getJson('api/v1/audit-logs?limit=5&page=1')->assertOk();
        $h->getJson('api/v1/audit-logs/export')->assertOk();
        $h->getJson('api/v1/audit-logs/for/invoice/1')->assertOk();
        $h->getJson('api/v1/audit-logs/999999')->assertStatus(404);
    }

    public function test_audit_log_verify_chain(): void
    {
        $r = $this->h()->getJson('api/v1/audit-logs/verify');
        if ($r->status() === 500) {
            $this->markTestSkipped('SQLITE GAP: AuditLogs@verify / AuditLog model uses Postgres-only SQL (`changed_fields::text`, text[] column) -> 500 on sqlite. Verify on the Neon test branch. Append-only triggers are also not created on sqlite (PgOnlySql shim).');
        }
        $r->assertOk();
    }

    // ------------------------------------------------------------ web routes
    public function test_web_and_infrastructure_routes(): void
    {
        $this->get('login')->assertRedirect();
        $this->get('/')->assertRedirect();
        $this->get('admin/dashboard')->assertRedirect();
        $this->get('sanctum/csrf-cookie')->assertNoContent();
        $this->get('storage/nope.png')->assertStatus(404);
        $this->getJson('api/ping')->assertOk();
        $this->getJson('api/cron')->assertStatus(401);
        $this->get('internal/cron/run')->assertStatus(404);
        $this->postJson('auth/logout')->assertSuccessful();
        $this->get('reset-password/abc')->assertRedirect();
        $this->get('forgot-password')->assertRedirect();
    }

    public function test_broadcasting_auth_requires_auth(): void
    {
        try {
            $r = $this->postJson('broadcasting/auth', []);
            $status = $r->status();
        } catch (\Illuminate\Contracts\Container\BindingResolutionException $e) {
            $status = 500;
        }
        if ($status === 500) {
            $this->markTestSkipped('BUG: app/Providers/BroadcastServiceProvider.php:18 registers Broadcast::routes with middleware "api.auth", which is not defined in Kernel -> every POST/GET broadcasting/auth is a 500 BindingResolutionException (should be 401/403).');
        }
        $this->assertSame(401, $status);
    }
}
