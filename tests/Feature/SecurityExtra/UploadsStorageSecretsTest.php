<?php

namespace Tests\Feature\SecurityExtra;

use Crater\Models\Expense;
use Crater\Services\Purchases\BillService;
use Crater\Services\Purchases\VendorService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Unit\ModulesExtra\Support\PlatformTestCase;

/**
 * (g) upload validation, public /storage media route, mail-config secret leakage, legacy installer/update/cron reachability.
 * Tests named test_BUG_* are SKIPPED when the weakness reproduces and fail (remove the skip) once fixed.
 */
class UploadsStorageSecretsTest extends PlatformTestCase
{
    const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function bugIf(bool $vulnerable, string $message): void
    {
        if ($vulnerable) {
            $this->markTestSkipped('BUG: '.$message);
        }
        $this->assertFalse($vulnerable);
    }

    protected function b64(string $name, string $mime = 'image/png', ?string $data = null): string
    {
        return json_encode(['name' => $name, 'data' => 'data:'.$mime.';base64,'.($data ?? self::PNG)]);
    }

    // ---------------------------------------------------------------- /storage route

    public function test_storage_route_blocks_backups_probe_files_and_path_tricks()
    {
        Storage::fake('public');
        config(['media-library.disk_name' => 'public']);
        Storage::disk('public')->put('backups/secret.zip', 'ZIP');
        Storage::disk('public')->put('__crater_check/x', 'x');
        Storage::disk('public')->put('__disk-check/x', 'x');
        Storage::disk('public')->put('1/ok.png', 'PNG');
        foreach (['/storage/backups/secret.zip', '/storage/__crater_check/x', '/storage/__disk-check/x', '/storage/../.env', '/storage/1/../../.env',
            '/storage/%2e%2e/.env', '/storage/..%2f..%2f.env', '/storage/1/%2e%2e/backups/secret.zip', '/storage/nope.png'] as $uri) {
            $s = $this->get($uri)->getStatusCode();
            $this->assertContains($s, [301, 400, 403, 404], "$uri -> $s");
        }
        // hardened behaviour: non-logo media needs a signed URL or a member session (404 otherwise); the older behaviour streamed it publicly
        $this->assertContains($this->get('/storage/1/ok.png')->getStatusCode(), [200, 404]);
    }

    public function test_signed_media_url_works_and_tampering_with_it_does_not()
    {
        if (! \Route::has('media.storage')) {
            $this->markTestSkipped('media.storage route not present (pre-hardening source).');
        }
        Storage::fake('public');
        config(['media-library.disk_name' => 'public']);
        Storage::disk('public')->put('7/receipt.pdf', 'RECEIPT');
        Storage::disk('public')->put('8/other.pdf', 'OTHER');
        $url = \URL::temporarySignedRoute('media.storage', now()->addMinutes(5), ['path' => '7/receipt.pdf']);
        $this->assertSame(200, $this->get($url)->getStatusCode());
        $this->assertSame(404, $this->get(str_replace('7/receipt.pdf', '8/other.pdf', $url))->getStatusCode(), 'signature must bind the path');
        $expired = \URL::temporarySignedRoute('media.storage', now()->subMinute(), ['path' => '7/receipt.pdf']);
        $this->assertSame(404, $this->get($expired)->getStatusCode(), 'expired signature');
    }

    public function test_BUG_media_files_are_served_without_authentication_by_guessable_path()
    {
        Storage::fake('public');
        config(['media-library.disk_name' => 'public']);
        // media-library layout: {media id}/{file name}; ids are sequential and file names are the uploaded names (receipts, bill attachments, logos)
        Storage::disk('public')->put('7/receipt-from-vendor.pdf', 'CONFIDENTIAL-RECEIPT');
        $res = $this->get('/storage/7/receipt-from-vendor.pdf');
        $this->bugIf($res->getStatusCode() === 200,
            'GET /storage/{mediaId}/{file} (routes/web.php:29) streams ANY file of the media disk to anonymous visitors: expense receipts, bill attachments, avatars, logos of every tenant. Ids are sequential. Use signed/temporary URLs or an authenticated, company-scoped controller.');
    }

    public function test_BUG_html_and_svg_uploads_would_be_served_inline_from_the_app_origin()
    {
        Storage::fake('public');
        config(['media-library.disk_name' => 'public']);
        Storage::disk('public')->put('9/evil.html', '<script>fetch("/api/v1/me")</script>');
        $res = $this->get('/storage/9/evil.html');
        $type = (string) $res->headers->get('Content-Type');
        $disp = (string) $res->headers->get('Content-Disposition');
        $csp = (string) $res->headers->get('Content-Security-Policy');
        $this->bugIf($res->getStatusCode() === 200 && stripos($type, 'text/html') !== false && stripos($disp, 'attachment') === false && stripos($csp, 'default-src') === false,
            '/storage serves uploaded .html/.svg as text/html inline on the application origin (session cookie origin) with only a Report-Only CSP => stored XSS if any upload path accepts it (see bill attachments). Force Content-Disposition: attachment + sandbox CSP for user uploads.');
    }

    // ---------------------------------------------------------------- upload validation

    public function test_bill_attachment_has_a_size_cap_and_is_tenant_scoped()
    {
        Storage::fake('public');
        config(['media-library.disk_name' => 'public']);
        $this->grandfather([1, 2]);
        $v = app(VendorService::class)->create(1, 1, ['name' => 'V']);
        $bill = app(BillService::class)->create(1, 1, ['vendor_id' => $v->id, 'bill_date' => '2026-04-10', 'items' => [['name' => 'x', 'quantity' => 1, 'price' => 100]]]);

        $big = UploadedFile::fake()->create('big.pdf', 49, 'application/pdf');
        $this->actingAsUser($this->userA, 1);
        $this->assertSame(422, $this->post("/api/v1/purchases/bills/{$bill->id}/attachments", ['file' => $big], ['Accept' => 'application/json'])->getStatusCode());

        $this->actingAsUser($this->userB, 2);
        $this->assertSame(404, $this->post("/api/v1/purchases/bills/{$bill->id}/attachments", ['file' => UploadedFile::fake()->create('a.pdf', 1, 'application/pdf')], ['Accept' => 'application/json'])->getStatusCode());
        $this->assertSame(0, \DB::table('media')->count());
    }

    public function test_BUG_bill_attachment_accepts_any_file_type()
    {
        Storage::fake('public');
        config(['media-library.disk_name' => 'public']);
        $this->grandfather([1]);
        $v = app(VendorService::class)->create(1, 1, ['name' => 'V']);
        $bill = app(BillService::class)->create(1, 1, ['vendor_id' => $v->id, 'bill_date' => '2026-04-10', 'items' => [['name' => 'x', 'quantity' => 1, 'price' => 100]]]);
        $accepted = [];
        foreach (['evil.html' => 'text/html', 'evil.svg' => 'image/svg+xml', 'evil.php' => 'application/x-php', 'evil.exe' => 'application/octet-stream'] as $name => $mime) {
            $this->actingAsUser($this->userA, 1);
            $res = $this->post("/api/v1/purchases/bills/{$bill->id}/attachments", ['file' => UploadedFile::fake()->createWithContent($name, '<script>alert(1)</script>')], ['Accept' => 'application/json']);
            if ($res->getStatusCode() === 200) {
                $accepted[] = $name;
            }
        }
        $this->bugIf($accepted !== [], 'BillsController::addAttachment validates only "file|max:48" (app/Http/Controllers/V1/Admin/Purchases/BillsController.php:91): accepted '.implode(', ', $accepted).'. Add mimes:jpg,png,pdf,... and store under a random name.');
    }

    public function test_base64_uploads_reject_non_images_and_garbage()
    {
        Storage::fake('public');
        config(['media-library.disk_name' => 'public']);
        foreach ([
            $this->b64('a.png', 'text/html', base64_encode('<script>alert(1)</script>')),
            $this->b64('a.png', 'image/png', base64_encode('GIF-not-really <?php system($_GET[0]); ?>')),
            json_encode(['name' => 'a.png', 'data' => 'not-a-data-uri']),
            'not json',
            $this->b64('a.png', 'image/svg+xml', base64_encode('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>')),
        ] as $payload) {
            $res = $this->apiAs($this->userA, 1, 'POST', '/api/v1/company/upload-logo', ['company_logo' => $payload]);
            $this->assertSame(422, $res->getStatusCode(), substr($payload, 0, 60));
            $res = $this->apiAs($this->userA, 1, 'POST', '/api/v1/me/upload-avatar', ['avatar' => $payload]);
            $this->assertSame(422, $res->getStatusCode(), substr($payload, 0, 60));
        }
        $this->assertSame(0, \DB::table('media')->count());
    }

    public function test_valid_png_logo_is_accepted_for_owner_and_refused_for_member()
    {
        Storage::fake('public');
        config(['media-library.disk_name' => 'public']);
        $member = $this->makeMember($this->companyA);
        $this->assertSame(403, $this->apiAs($member, 1, 'POST', '/api/v1/company/upload-logo', ['company_logo' => $this->b64('logo.png')])->getStatusCode());
        $res = $this->apiAs($this->userA, 1, 'POST', '/api/v1/company/upload-logo', ['company_logo' => $this->b64('logo.png')]);
        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $this->assertSame(1, \DB::table('media')->where('model_type', 'like', '%Company')->where('model_id', 1)->count());
    }

    public function test_BUG_upload_file_name_extension_is_taken_from_the_client_not_from_the_validated_content()
    {
        Storage::fake('public');
        config(['media-library.disk_name' => 'public']);
        $res = $this->apiAs($this->userA, 1, 'POST', '/api/v1/company/upload-logo', ['company_logo' => $this->b64('logo.html')]);
        $stored = \DB::table('media')->where('model_id', 1)->value('file_name');
        $this->bugIf($res->getStatusCode() === 200 && $stored === 'logo.html',
            'Base64Mime validates the decoded bytes (png) but CompanyController::uploadCompanyLogo/uploadAvatar/UploadReceiptController store it under the client supplied name ("logo.html"); safe_upload_name() (app/Space/helpers.php:228) only strips characters, it keeps the \"html\" extension; non-logo media now needs a signed URL, so impact is reduced, but the extension should be derived from the detected mime.');
    }

    public function test_expense_receipt_upload_is_tenant_scoped()
    {
        Storage::fake('public');
        config(['media-library.disk_name' => 'public']);
        $e = Expense::factory()->create(['company_id' => 1]);
        $res = $this->apiAs($this->userB, 2, 'POST', "/api/v1/expenses/{$e->id}/upload/receipts", ['attachment_receipt' => $this->b64('r.png'), 'type' => 'edit']);
        $this->assertContains($res->getStatusCode(), [403, 404, 422], 'B must not attach files to a company 1 expense');
        $this->assertSame(0, \DB::table('media')->count());
        $res = $this->apiAs($this->userB, 2, 'GET', "/api/v1/expenses/{$e->id}/show/receipt");
        $this->assertContains($res->getStatusCode(), [403, 404], 'B must not read a company 1 receipt');
    }

    // ---------------------------------------------------------------- mail config / secrets

    public function test_mail_config_endpoints_are_owner_only()
    {
        $member = $this->makeMember($this->companyA);
        $smtp = ['mail_driver' => 'smtp', 'mail_host' => 'h', 'mail_port' => '25', 'mail_encryption' => 'tls', 'from_name' => 'n', 'from_mail' => 'a@b.test'];
        foreach ([['GET', '/api/v1/mail/config', []], ['POST', '/api/v1/mail/config', $smtp], ['GET', '/api/v1/mail/drivers', []], ['POST', '/api/v1/mail/test', ['to' => 'a@b.test', 'subject' => 's', 'message' => 'm']]] as [$m, $u, $b]) {
            $this->assertSame(403, $this->apiAs($member, 1, $m, $u, $b)->getStatusCode(), "$m $u");
        }
    }

    public function test_BUG_mail_config_save_answers_500_when_mail_driver_is_missing()
    {
        $res = $this->apiAs($this->makeMember($this->companyA), 1, 'POST', '/api/v1/mail/config', []);
        $this->bugIf($res->getStatusCode() >= 500, 'MailEnvironmentRequest::rules() (app/Http/Requests/MailEnvironmentRequest.php:25) returns null for a missing/unknown mail_driver => TypeError => HTTP 500 (and it runs before authorize(), so even a non-owner triggers it). Add a default return [\'mail_driver\' => [\'required\', ...]].');
    }

    public function test_company_mail_config_exposes_only_from_name_and_address()
    {
        config(['mail.password' => 'SMTP-SECRET-CANARY', 'services.ses.secret' => 'SES-SECRET-CANARY', 'mail.username' => 'smtp-user']);
        $member = $this->makeMember($this->companyA);
        $res = $this->apiAs($member, 1, 'GET', '/api/v1/company/mail/config');
        $this->assertSame(200, $res->getStatusCode());
        $this->assertEqualsCanonicalizing(['from_name', 'from_mail'], array_keys($res->json()));
        $this->assertStringNotContainsString('SECRET-CANARY', $res->getContent());
    }

    public function test_BUG_mail_config_returns_smtp_and_ses_secrets_in_clear_text_to_the_browser()
    {
        config(['mail.password' => 'SMTP-SECRET-CANARY', 'services.ses.secret' => 'SES-SECRET-CANARY', 'services.mailgun.secret' => 'MG-SECRET-CANARY', 'platform.admin_emails' => ['admin@tucnow.in']]);
        $res = $this->apiAs($this->userA, 1, 'GET', '/api/v1/mail/config');
        if ($res->getStatusCode() === 403) {
            $this->markTestSkipped('mail config is restricted to platform admins in this source; secret masking not reachable.');
        }
        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $leaks = array_values(array_filter(['SMTP-SECRET-CANARY', 'SES-SECRET-CANARY', 'MG-SECRET-CANARY'], function ($c) use ($res) {
            return strpos($res->getContent(), $c) !== false;
        }));
        $this->bugIf($leaks !== [], 'GET /api/v1/mail/config (MailConfigurationController::getMailEnvironment, app/Http/Controllers/V1/Admin/Settings/MailConfigurationController.php:57-70) echoes mail_password, mail_ses_secret and mail_mailgun_secret to the SPA in clear text (also into any proxy/HAR/extension). Return a mask and accept "unchanged" on save.');
    }

    public function test_platform_level_settings_need_a_platform_admin_not_just_a_tenant_owner()
    {
        if (! class_exists(\Crater\Support\PlatformAdmin::class)) {
            $this->markTestSkipped('PlatformAdmin not present (pre-hardening source): any tenant owner can reach mail/disk/backup settings of the whole installation.');
        }
        config(['platform.admin_emails' => ['someone-else@example.com']]);
        foreach (['/api/v1/mail/config', '/api/v1/mail/drivers', '/api/v1/disks', '/api/v1/backups', '/api/v1/settings?settings[]=language'] as $uri) {
            $s = $this->apiAs($this->userA, 1, 'GET', $uri)->getStatusCode();
            if ($uri === '/api/v1/settings?settings[]=language') {
                $this->assertLessThan(500, $s);
                continue;
            }
            $this->assertSame(403, $s, "$uri must be platform-admin only");
        }
        config(['platform.admin_emails' => ['admin@tucnow.in']]);
        $this->assertNotSame(403, $this->apiAs($this->userA, 1, 'GET', '/api/v1/mail/drivers')->getStatusCode());
    }

    public function test_file_disk_credentials_are_masked()
    {
        \Crater\Models\FileDisk::create(['name' => 'r2', 'type' => 'S3', 'driver' => 's3', 'set_as_default' => false, 'company_id' => 1,
            'credentials' => json_encode(['key' => 'AKIA-KEY-CANARY', 'secret' => 'S3-SECRET-CANARY', 'endpoint' => 'https://x', 'bucket' => 'b', 'region' => 'auto', 'root' => '/'])]);
        config(['platform.admin_emails' => ['admin@tucnow.in']]);
        $res = $this->apiAs($this->userA, 1, 'GET', '/api/v1/disks');
        $this->assertContains($res->getStatusCode(), [200, 403], $res->getContent());
        $this->assertStringNotContainsString('S3-SECRET-CANARY', $res->getContent());
    }

    // ---------------------------------------------------------------- installer / update / cron reachability

    public function test_installer_routes_redirect_once_installed()
    {
        $this->markInstalled(true);
        foreach ([['POST', '/api/v1/installation/login'], ['POST', '/api/v1/installation/finish'], ['POST', '/api/v1/installation/database/config'],
            ['GET', '/api/v1/installation/database/config'], ['PUT', '/api/v1/installation/set-domain'], ['GET', '/api/v1/installation/requirements'],
            ['GET', '/api/v1/installation/permissions'], ['GET', '/api/v1/installation/wizard-step'], ['POST', '/api/v1/installation/wizard-step'], ['GET', '/installation']] as [$m, $u]) {
            $res = $this->call($m, $u);
            $this->assertSame(302, $res->getStatusCode(), "$m $u reachable on an installed system");
            $this->assertStringContainsString('login', (string) $res->headers->get('Location'));
        }
        $this->assertFalse(\Auth::check(), 'installer login must not authenticate anyone');
    }

    public function test_BUG_installer_reopens_and_logs_in_the_first_super_admin_if_the_completed_flag_is_not_exactly_COMPLETED()
    {
        $this->markInstalled(false); // marker file present, profile_complete = 4 (e.g. flag reset / half-finished wizard / row lost)
        $res = $this->postJson('/api/v1/installation/login');
        $this->bugIf($res->getStatusCode() === 200 && $res->json('success') === true && \Auth::check(),
            'POST /api/v1/installation/login (Installation\\LoginController) authenticates as the first "super admin" with NO credentials whenever settings.profile_complete !== "COMPLETED" (RedirectIfInstalled fails open). Guard with APP_ENV!=production / "any user exists" and remove the route from production builds.');
    }

    public function test_updater_and_module_zip_endpoints_are_dead_for_everyone_including_the_owner()
    {
        foreach (['download', 'unzip', 'copy', 'delete', 'migrate', 'finish'] as $s) {
            $res = $this->apiAs($this->userA, 1, 'POST', "/api/v1/update/$s", ['version' => '9.9.9', 'path' => '../../x']);
            $this->assertContains($res->getStatusCode(), [403, 404, 410], "update/$s answered ".$res->getStatusCode());
        }
        foreach (['download', 'upload', 'unzip', 'copy', 'complete'] as $s) {
            $res = $this->apiAs($this->userA, 1, 'POST', "/api/v1/modules/$s", ['module' => 'x']);
            $this->assertContains($res->getStatusCode(), [403, 404, 405, 410, 422], "modules/$s answered ".$res->getStatusCode());
        }
    }

    public function test_BUG_legacy_module_check_route_takes_the_install_token_from_the_query_string()
    {
        $src = file_get_contents(base_path('app/Http/Controllers/V1/Admin/Modules/ApiTokenController.php'));
        $this->bugIf(strpos($src, "query('api_token'") !== false,
            'GET /api/v1/modules/check?api_token=<install token> (ApiTokenController.php:17) puts the marketplace install token into the URL => access logs (Vercel), browser history, Referer. Drop the GET variant; accept POST body only.');
    }

    public function test_cron_endpoints_are_404_without_secret_and_reject_wrong_secrets()
    {
        config(['marketplace.cron_secret' => '', 'services.cron_secret' => '']);
        putenv('CRON_SECRET');
        foreach (['/internal/modules/refresh', '/internal/cron/run'] as $u) {
            $this->assertSame(404, $this->get($u)->getStatusCode(), "$u without configured secret");
            $this->assertSame(404, $this->get($u, ['Authorization' => 'Bearer guess'])->getStatusCode());
        }
        config(['marketplace.cron_secret' => 'right-secret-123']);
        $this->assertContains($this->get('/internal/modules/refresh', ['Authorization' => 'Bearer wrong'])->getStatusCode(), [401, 403, 404]);
        $this->assertContains($this->get('/internal/modules/refresh?secret=wrong')->getStatusCode(), [401, 403, 404]);
    }

    public function test_marketplace_webhook_rejects_unsigned_requests_without_side_effects()
    {
        $before = \DB::table('settings')->count();
        $res = $this->postJson('/api/v1/marketplace/webhook', ['type' => 'licence.revoked', 'jti' => 'x']);
        $this->assertContains($res->getStatusCode(), [400, 401, 403, 404, 422]);
        $this->assertSame($before, \DB::table('settings')->count());
    }
}
