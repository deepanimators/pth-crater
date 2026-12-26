<?php

namespace Tests\Feature\Modules;

use Crater\Models\Setting;
use Crater\Support\Modules\MarketplaceSettings;
use Crater\Support\Modules\ModuleGate;
use Crater\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Route;
use Tests\Unit\ModulesExtra\Support\PlatformTestCase;

/**
 * (a) marketplace token never plaintext / never reaches the frontend; module.json validity; owner-only management;
 * legacy ZIP installer endpoints disabled; observers/jobs gating (CLAUDE.md rule).
 */
class ModuleLicenceSecretsTest extends PlatformTestCase
{
    const TOKEN = 'INSTALLTOKEN-abcdef0123456789-PLAINTEXT-CANARY';
    const SECRET = 'INSTALLSECRET-0123456789-PLAINTEXT-CANARY';
    const JWT = 'eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiJ4In0.LICENCE-JWT-CANARY';

    protected function connected(): void
    {
        $s = app(MarketplaceSettings::class);
        $s->setInstallToken(self::TOKEN);
        $s->setInstallSecret(self::SECRET);
        $s->set('marketplace_license_token', self::JWT);
        $this->resetModules();
    }

    public function test_install_token_and_secret_are_stored_encrypted_never_plaintext()
    {
        $this->connected();
        foreach (['marketplace_install_token' => self::TOKEN, 'marketplace_install_secret' => self::SECRET] as $key => $plain) {
            $raw = \DB::table('settings')->where('option', $key)->value('value');
            $this->assertNotEmpty($raw, $key);
            $this->assertStringNotContainsString($plain, $raw, "$key stored in plaintext");
            $this->assertNotSame($plain, $raw);
        }
        $this->assertSame(self::TOKEN, app(MarketplaceSettings::class)->installToken());
        // no plaintext anywhere in the settings table
        $all = json_encode(\DB::table('settings')->get());
        $this->assertStringNotContainsString(self::TOKEN, $all);
        $this->assertStringNotContainsString(self::SECRET, $all);
    }

    public function test_frontend_endpoints_never_return_token_secret_or_licence_jwt()
    {
        $this->connected();
        $this->grandfather([1]);
        $leaks = [];
        foreach (['/api/v1/bootstrap', '/api/v1/modules', '/api/v1/modules/accounting', '/api/v1/config?key=x', '/api/v1/settings?settings[]=marketplace_install_token',
            '/api/v1/company/settings?settings[]=marketplace_install_token', '/api/v1/me', '/api/v1/me/settings', '/api/v1/auth/check', '/api/v1/modules/check'] as $uri) {
            $res = $this->apiAs($this->userA, 1, 'GET', $uri);
            $body = (string) $res->getContent();
            foreach ([self::TOKEN, self::SECRET, self::JWT, base64_encode(self::TOKEN)] as $canary) {
                if (strpos($body, $canary) !== false) {
                    $leaks[] = "$uri leaks $canary";
                }
            }
            $this->assertLessThan(500, $res->getStatusCode(), "$uri -> ".$res->getStatusCode());
        }
        $this->assertSame([], $leaks);
    }

    public function test_settings_api_refuses_marketplace_keys()
    {
        $this->connected();
        $res = $this->apiAs($this->userA, 1, 'POST', '/api/v1/settings', ['settings' => ['marketplace_install_token' => 'EVIL', 'marketplace_license_token' => 'EVIL']]);
        $this->assertLessThan(500, $res->getStatusCode());
        $this->assertSame(self::JWT, app(MarketplaceSettings::class)->licenseToken());
        $this->assertNotSame('EVIL', Setting::getSetting('marketplace_license_token'));
    }

    public function test_company_settings_api_cannot_inject_marketplace_keys_or_enable_modules()
    {
        $this->grandfather([1]);
        $res = $this->apiAs($this->userB, 2, 'POST', '/api/v1/company/settings', ['settings' => ['marketplace_license_token' => 'EVIL', 'accounting_enabled' => 'YES']]);
        $this->assertSame(402, $this->apiAs($this->userB, 2, 'GET', '/api/v1/accounting/accounts')->getStatusCode(), 'company setting must not unlock a module');
    }

    public function test_company_settings_endpoint_rejects_reserved_and_unknown_keys()
    {
        $this->grandfather([1]);
        foreach (['marketplace_license_token', 'marketplace_anything_new', 'not_a_known_company_setting'] as $key) {
            $res = $this->apiAs($this->userB, 2, 'POST', '/api/v1/company/settings', ['settings' => [$key => 'EVIL']]);
            $this->assertSame(422, $res->getStatusCode(), $key);
            $this->assertFalse(\DB::table('company_settings')->where('option', $key)->exists(), "$key must not be stored");
        }
        // one bad key rejects the whole request: nothing is partially applied
        $res = $this->apiAs($this->userB, 2, 'POST', '/api/v1/company/settings', ['settings' => ['language' => 'en', 'marketplace_x' => '1']]);
        $this->assertSame(422, $res->getStatusCode());
        // a known preference still saves
        $this->assertSame(200, $this->apiAs($this->userB, 2, 'POST', '/api/v1/company/settings', ['settings' => ['language' => 'en']])->getStatusCode());
    }

    public function test_editing_module_tables_directly_cannot_unlock_module()
    {
        $this->grandfather([1]);
        \Crater\Models\ModuleLicense::create(['slug' => 'accounting', 'status' => 'active', 'source' => 'marketplace']);
        \Crater\Models\CompanyModule::create(['company_id' => 2, 'slug' => 'accounting', 'enabled' => true]);
        $this->resetModules();
        $this->assertFalse(ModuleGate::allows('accounting', 2));
    }

    public function test_module_management_endpoints_are_owner_only()
    {
        $this->grandfather([1]);
        $member = $this->makeMember($this->companyA);
        foreach ([['GET', '/api/v1/modules'], ['POST', '/api/v1/modules/accounting/disable'], ['POST', '/api/v1/modules/connect'],
            ['POST', '/api/v1/modules/disconnect'], ['POST', '/api/v1/modules/refresh'], ['POST', '/api/v1/modules/accounting/checkout']] as [$m, $uri]) {
            $this->assertSame(403, $this->apiAs($member, 1, $m, $uri, ['token' => str_repeat('a', 32)])->getStatusCode(), "$m $uri must be owner only");
        }
    }

    public function test_company_b_owner_cannot_disable_company_a_module()
    {
        $this->grandfather([1, 2]);
        $this->apiAs($this->userB, 1, 'POST', '/api/v1/modules/accounting/disable'); // header 1 is rewritten to company 2
        $this->resetModules();
        $this->assertTrue(ModuleGate::allows('accounting', 1), 'company 1 must stay enabled');
        $this->assertFalse(\DB::table('company_modules')->where('company_id', 1)->where('enabled', false)->exists());
    }

    public function test_legacy_zip_installer_and_update_endpoints_are_dead_or_owner_only()
    {
        foreach (['download', 'upload', 'unzip', 'copy', 'complete'] as $step) {
            $res = $this->apiAs($this->userA, 1, 'POST', '/api/v1/modules/'.$step, ['module' => 'x', 'path' => '../../etc']);
            $this->assertContains($res->getStatusCode(), [404, 410, 405, 403, 422], "modules/$step -> ".$res->getStatusCode());
            $this->assertNotContains($res->getStatusCode(), [200, 201, 500]);
        }
        $member = $this->makeMember($this->companyA);
        foreach (['download', 'unzip', 'copy', 'delete', 'migrate', 'finish'] as $step) {
            $res = $this->apiAs($member, 1, 'POST', '/api/v1/update/'.$step, ['version' => '9.9.9', 'path' => 'x']);
            $this->assertContains($res->getStatusCode(), [401, 403, 404, 410], "update/$step by non owner -> ".$res->getStatusCode());
        }
    }

    public function test_module_json_manifests_are_valid_and_registry_has_no_errors()
    {
        $registry = new ModuleRegistry();
        $this->assertSame([], $registry->errors());
        $onDisk = array_map(function ($file) {
            return json_decode(file_get_contents($file), true)['slug'];
        }, glob(base_path('Modules/*/module.json')));
        $this->assertEqualsCanonicalizing($onDisk, array_keys($registry->all()), 'registry lists exactly the module.json files on disk');
        $this->assertEmpty(array_diff(['accounting', 'banking', 'purchases', 'audit-log', 'ai-assistant'], array_keys($registry->all())), 'core modules stay registered');
        foreach (glob(base_path('Modules/*/module.json')) as $file) {
            $j = json_decode(file_get_contents($file), true);
            $this->assertIsArray($j, $file.' is not valid JSON');
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9-]{1,40}$/', $j['slug']);
            $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $j['version']);
            $this->assertNotEmpty($j['tucbook']['commerce']['sku']);
            $this->assertStringStartsWith('tb-', $j['tucbook']['commerce']['sku']);
            $this->assertContains($j['tucbook']['on_disable'], ['readonly', 'hidden']);
            foreach ($j['tucbook']['depends_on'] as $dep) {
                $this->assertTrue($registry->has($dep), "$dep missing");
            }
            $this->assertSame(basename(dirname($file)), $j['name']);
            // owner-only abilities on every module that holds financial data
            if (in_array($j['slug'], ['accounting', 'banking', 'purchases', 'audit-log'], true)) {
                $this->assertTrue((bool) ($j['tucbook']['abilities'][0]['owner_only'] ?? false), $j['slug'].' ability must be owner_only');
            }
        }
        // dependency order: accounting before banking/purchases
        $order = array_keys($registry->all());
        $this->assertLessThan(array_search('banking', $order), array_search('accounting', $order));
        $this->assertLessThan(array_search('purchases', $order), array_search('accounting', $order));
    }

    public function test_every_manifest_slug_that_owns_tables_has_those_tables_in_the_schema()
    {
        foreach (glob(base_path('Modules/*/module.json')) as $file) {
            $j = json_decode(file_get_contents($file), true);
            foreach ($j['tucbook']['migrations']['tables'] as $t) {
                $this->assertTrue(\Schema::hasTable($t), $j['slug'].": table $t declared but not migrated");
            }
        }
    }

    public function test_ai_assistant_routes_require_authentication_and_the_module_licence()
    {
        $aiRoutes = array_filter(iterator_to_array(Route::getRoutes()), function ($r) {
            return preg_match('#assistant|copilot|/ai(/|$)#i', $r->uri());
        });
        $this->assertNotEmpty($aiRoutes, 'the AiAssistant module registers its routes');

        foreach ($aiRoutes as $r) {
            $mw = array_map('strval', $r->gatherMiddleware());
            $this->assertNotEmpty(preg_grep('/^auth(:|$)/', $mw), $r->uri().' must require authentication');
            $this->assertContains('module:ai-assistant', $mw, $r->uri().' must sit behind the module licence gate');
        }
    }

    public function test_posting_observers_and_jobs_are_gated_by_ModuleGate_but_audit_capture_and_removals_are_not()
    {
        // CLAUDE.md: "observers/jobs with ModuleGate::allows()" - posting is gated, data the customer owns is not paywalled.
        \Crater\Services\Accounting\PostingQueue::reset();
        $this->grandfather([1]);
        $this->assertTrue(\Crater\Services\Accounting\PostingQueue::moduleAllows(1), 'grandfathered company keeps posting');
        $this->assertFalse(\Crater\Services\Accounting\PostingQueue::moduleAllows(2), 'unlicensed company does not post');

        $pending = new \ReflectionProperty(\Crater\Services\Accounting\PostingQueue::class, 'pending');
        $pending->setAccessible(true);
        \Crater\Services\Accounting\PostingQueue::touch('invoice', 10, 2);              // save of an invoice: not queued
        $this->assertSame([], $pending->getValue()['invoice']);
        \Crater\Services\Accounting\PostingQueue::touch('invoice', 10, 2, true);        // removal: always queued (journal is reversed)
        $this->assertSame([10 => 2], $pending->getValue()['invoice']);
        \Crater\Services\Accounting\PostingQueue::reset();

        $src = function ($f) {
            return file_get_contents(base_path($f));
        };
        $this->assertStringContainsString('PostingQueue::moduleAllows', $src('app/Services/Accounting/PurchasePostingService.php'));
        $this->assertStringContainsString('ModuleGate::allows', $src('app/Services/Accounting/PostingQueue.php'));
        // the audit trail is core and tamper-evident (append-only): its capture observer is deliberately NOT paywalled;
        // only its viewer routes sit behind module:audit-log (docs/modules/02 s9: "capture observer stays core").
        $this->assertStringNotContainsString('ModuleGate', $src('app/Services/Audit/AuditObserver.php'));
    }
}
