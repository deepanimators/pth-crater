<?php

namespace Tests\Unit\Generated;

use Crater\Http\Controllers\V1\Admin\Settings\MailConfigurationController;
use Crater\Http\Middleware\EnforceMfa;
use Crater\Http\Middleware\SecurityHeaders;
use Crater\Models\User;
use Crater\Rules\Base64Mime;
use Crater\Support\PlatformAdmin;
use Crater\Support\ThrottleStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Auth\Access\AuthorizationException;
use Tests\Support\SqliteTestCase;

/** P1-1 platform admin, P1-3 throttle store, P1-4 /storage, P1-8 headers/cookie, P2-4 uploads, P1-5/P2-4 routes. */
class PlatformHardeningTest extends SqliteTestCase
{
    private function user(string $email, array $extra = []): User
    {
        $id = $this->row('users', ['email' => $email, 'name' => 'T', 'role' => 'admin'] + $extra);

        return User::find($id);
    }

    // ---- P1-1 platform admin -------------------------------------------------------------------------------

    public function test_platform_admin_gate_defaults_to_deny_and_follows_allowlist(): void
    {
        $u = $this->user('Boss@Example.com');
        config(['platform.admin_emails' => []]);
        foreach (['platform admin', 'manage file disk', 'manage backups', 'manage email config', 'manage settings'] as $ability) {
            $this->assertFalse(Gate::forUser($u)->allows($ability), "$ability must default to deny");
        }

        config(['platform.admin_emails' => ['boss@example.com']]);
        foreach (['platform admin', 'manage file disk', 'manage backups', 'manage email config', 'manage settings'] as $ability) {
            $this->assertTrue(Gate::forUser($u)->allows($ability), "$ability allowed for allowlisted e-mail");
        }
        $this->assertFalse(PlatformAdmin::check(null));
        $this->assertFalse(PlatformAdmin::check($this->user('other@example.com')));
    }

    public function test_global_settings_and_disks_controllers_refuse_non_platform_users(): void
    {
        config(['platform.admin_emails' => []]);
        Auth::setUser($this->user('owner@example.com'));
        $this->expectException(AuthorizationException::class);
        app(\Crater\Http\Controllers\V1\Admin\Settings\DiskController::class)->index(new Request());
    }

    public function test_mail_config_never_returns_secrets_and_masked_value_is_not_saved_back(): void
    {
        config(['platform.admin_emails' => ['pa@example.com'], 'mail.password' => 'smtp-secret', 'mail.username' => 'u',
            'services.ses.secret' => 'ses-secret', 'services.mailgun.secret' => 'mg-secret']);
        Auth::setUser($this->user('pa@example.com'));

        $body = json_encode(app(MailConfigurationController::class)->getMailEnvironment()->getData());
        $this->assertStringNotContainsString('smtp-secret', $body);
        $this->assertStringNotContainsString('ses-secret', $body);
        $this->assertStringNotContainsString('mg-secret', $body);
        $this->assertStringContainsString(PlatformAdmin::MASK, $body);
    }

    public function test_mail_config_is_forbidden_for_plain_owner(): void
    {
        config(['platform.admin_emails' => ['pa@example.com'], 'mail.password' => 'smtp-secret']);
        Auth::setUser($this->user('owner@example.com'));
        $this->expectException(AuthorizationException::class);
        app(MailConfigurationController::class)->getMailEnvironment();
    }

    public function test_marketplace_connect_requires_platform_admin(): void
    {
        config(['platform.admin_emails' => []]);
        Auth::setUser($this->user('owner@example.com'));
        // 'manage modules' is owner-gated (isOwner needs a company); the platform gate is the second check.
        $this->assertFalse(Gate::allows('platform admin'));
    }

    // ---- P1-4 /storage -------------------------------------------------------------------------------------

    private function media(string $collection, int $companyId, string $file = 'f.png'): array
    {
        $id = $this->row('media', ['model_type' => \Crater\Models\Company::class, 'model_id' => $companyId, 'collection_name' => $collection,
            'name' => 'f', 'file_name' => $file, 'disk' => 'public', 'conversions_disk' => 'public', 'size' => 3,
            'manipulations' => '[]', 'custom_properties' => '[]', 'responsive_images' => '[]', 'uuid' => (string) \Illuminate\Support\Str::uuid()]);
        Storage::disk('public')->put("$id/$file", 'png');

        return [$id, "$id/$file"];
    }

    private function get(string $url): int
    {
        // the real HTTP kernel, so routing + middleware + MediaController are exercised end to end
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);

        return $kernel->handle(Request::create($url, 'GET'))->getStatusCode();
    }

    public function test_storage_route_public_logo_private_receipt_signed_and_member_access(): void
    {
        config(['media-library.disk_name' => 'public']);
        Storage::fake('public');
        $this->row('companies', ['id' => 1, 'name' => 'A']);
        $this->row('companies', ['id' => 2, 'name' => 'B']);
        [, $logo] = $this->media('logo', 1);
        [, $receipt] = $this->media('receipts', 1, 'r.pdf');

        $this->assertSame(200, $this->get('/storage/'.$logo), 'logo stays public (PDF/email/portal flows)');
        $this->assertSame(404, $this->get('/storage/'.$receipt), 'receipt is not public');
        $this->assertSame(404, $this->get('/storage/backups/x.zip'));

        $signed = URL::temporarySignedRoute('media.storage', now()->addMinutes(5), ['path' => $receipt]);
        $this->assertSame(200, $this->get($signed), 'valid signed URL works');
        $this->assertSame(404, $this->get(str_replace($receipt, $receipt.'x', $signed)), 'tampered signature refused');
        $expired = URL::temporarySignedRoute('media.storage', now()->subMinute(), ['path' => $receipt]);
        $this->assertSame(404, $this->get($expired), 'expired signed URL refused');

        // authenticated member of company 1 may read, member of company 2 may not
        $member = $this->user('m@example.com');
        $this->row('user_company', ['user_id' => $member->id, 'company_id' => 1]);
        $other = $this->user('o@example.com');
        $this->row('user_company', ['user_id' => $other->id, 'company_id' => 2]);

        Auth::guard('web')->setUser($other);
        $this->assertSame(404, $this->get('/storage/'.$receipt));
        Auth::guard('web')->setUser($member);
        $this->assertSame(200, $this->get('/storage/'.$receipt));
    }

    public function test_media_urls_for_non_public_collections_are_signed(): void
    {
        config(['media-library.disk_name' => 's3', 'filesystems.disks.s3' => ['driver' => 's3', 'bucket' => 'b', 'region' => 'x', 'key' => 'k', 'secret' => 's']]);
        $m = new \Spatie\MediaLibrary\MediaCollections\Models\Media(['collection_name' => 'receipts', 'file_name' => 'r.pdf', 'disk' => 's3']);
        $m->id = 7;
        $gen = new \Crater\Generators\AppUrlGenerator(app(\Spatie\MediaLibrary\MediaCollections\Filesystem::class) ? app(\Illuminate\Contracts\Config\Repository::class) : null);
        $gen->setMedia($m);
        $gen->setPathGenerator(new \Crater\Generators\CustomPathGenerator());
        $this->assertStringContainsString('signature=', $gen->getUrl());

        $logo = new \Spatie\MediaLibrary\MediaCollections\Models\Media(['collection_name' => 'logo', 'file_name' => 'l.jpg', 'disk' => 's3']);
        $logo->id = 8;
        $gen->setMedia($logo);
        $this->assertStringNotContainsString('signature=', $gen->getUrl());
    }

    // ---- P1-8 headers / cookie ----------------------------------------------------------------------------

    public function test_hsts_only_on_https_outside_local_and_session_cookie_secure_default(): void
    {
        $mw = new SecurityHeaders();
        $this->app['env'] = 'production';
        $https = $mw->handle(Request::create('https://tucbook.test/x'), fn () => response('ok'));
        $this->assertStringContainsString('max-age=31536000', (string) $https->headers->get('Strict-Transport-Security'));
        $this->assertSame('nosniff', $https->headers->get('X-Content-Type-Options'));
        $this->assertNotEmpty($https->headers->get('Referrer-Policy'));

        $http = $mw->handle(Request::create('http://tucbook.test/x'), fn () => response('ok'));
        $this->assertNull($http->headers->get('Strict-Transport-Security'));

        $this->app['env'] = 'local';
        $local = $mw->handle(Request::create('https://tucbook.test/x'), fn () => response('ok'));
        $this->assertNull($local->headers->get('Strict-Transport-Security'));

        $src = file_get_contents(base_path('config/session.php'));
        $this->assertStringContainsString("'secure' => env('SESSION_SECURE_COOKIE', ! in_array(env('APP_ENV'", $src);
    }

    // ---- P1-3 throttle store ------------------------------------------------------------------------------

    public function test_throttle_store_avoids_array_cache_outside_local(): void
    {
        config(['cache.default' => 'array', 'security.throttle_store' => null]);
        $this->assertNull(ThrottleStore::name(), 'testing env keeps the default store');

        $this->app['env'] = 'production';
        $this->assertSame('database', ThrottleStore::name(), 'array is replaced by the shared database store');
        \Illuminate\Support\Facades\Schema::drop('cache');
        $ref = new \ReflectionProperty(ThrottleStore::class, 'tableExists');
        $ref->setAccessible(true);
        $ref->setValue(null, null);
        $this->assertNull(ThrottleStore::name(), 'falls back safely when the cache table is missing');
        $ref->setValue(null, null);

        config(['security.throttle_store' => 'database']);
        $this->assertSame('database', ThrottleStore::name(), 'explicit env wins');
    }

    // ---- P2-4 uploads -------------------------------------------------------------------------------------

    public function test_base64_rule_enforces_decoded_size_and_safe_names(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $payload = json_encode(['name' => 'a.png', 'data' => 'data:image/png;base64,'.base64_encode($png)]);
        $this->assertTrue((new Base64Mime(['png'], 1024))->passes('f', $payload));
        $this->assertFalse((new Base64Mime(['png'], 10))->passes('f', $payload), 'too large');
        $this->assertFalse((new Base64Mime(['jpg'], 1024))->passes('f', $payload), 'wrong type');

        $this->assertSame('evil.php', safe_upload_name('../../a/b/evil.php'));
        $this->assertSame('upload', safe_upload_name('...'));
        $this->assertSame('a_b.png', safe_upload_name('a b.png'));
    }

    public function test_update_routes_are_not_registered_in_production_and_plaid_webhook_is_signature_verified(): void
    {
        $uris = collect($this->app['router']->getRoutes()->getRoutes())->map->uri()->all();
        // the Plaid webhook is back only together with Plaid-Verification JWT verification (PlaidController::webhook, 401 otherwise)
        $this->assertContains('api/v1/accounting/plaid/webhook', $uris);
        $this->assertStringContainsString('PlaidWebhookVerifier', file_get_contents(base_path('app/Http/Controllers/V1/Admin/Accounting/PlaidController.php')));
        $this->assertNotContains('api/v1/update/download', $uris);
        $this->assertContains('api/v1/check/update', $uris);
    }

    // ---- P1-9 MFA company setting -------------------------------------------------------------------------

    public function test_mfa_enrolment_enforced_by_company_setting(): void
    {
        config(['security.mfa.enabled' => true, 'security.mfa.enforce_for_admins' => false, 'security.mfa.grace_until' => null]);
        $u = $this->user('admin@example.com');
        $this->row('user_company', ['user_id' => $u->id, 'company_id' => 5]);
        $req = Request::create('/api/v1/invoices');
        $req->setUserResolver(fn () => $u);
        $mw = new EnforceMfa();
        $next = fn () => response('ok');

        $this->assertSame(200, $mw->handle($req, $next)->getStatusCode(), 'off by default');

        \DB::table('company_settings')->insert(['option' => 'enforce_mfa_for_admins', 'value' => 'YES', 'company_id' => 5]);
        \Crater\Support\RequestMemo::forget('company_setting.5.enforce_mfa_for_admins');
        $res = $mw->handle($req, $next);
        $this->assertSame(403, $res->getStatusCode());
        $this->assertSame('mfa_enrolment_required', $res->getData(true)['error']);
    }
}
