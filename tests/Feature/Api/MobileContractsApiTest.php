<?php

namespace Tests\Feature\Api;

use Crater\Models\User;

/** GET /app/version-policy (public, env-driven) and the slim bootstrap (?slim=1) used by the mobile app. */
class MobileContractsApiTest extends ApiTestCase
{
    private function policy(array $override = []): void
    {
        config(['mobile.version_policy.android' => $override + [
            'minimum' => '6.0.0', 'latest' => '6.2.0', 'store_url' => 'https://play.google.com/store/apps/details?id=com.tucbook.app', 'force_update' => false,
        ]]);
    }

    public function test_version_policy_is_public_and_validates_input(): void
    {
        $this->getJson('api/v1/app/version-policy')->assertStatus(422);
        $this->getJson('api/v1/app/version-policy?platform=windows')->assertStatus(422);
        $this->getJson('api/v1/app/version-policy?platform=ios&version=not-a-version')->assertStatus(422);
        $this->getJson('api/v1/app/version-policy?platform=ios')->assertOk();   // no token needed
    }

    public function test_version_below_minimum_forces_the_update(): void
    {
        $this->policy();

        $this->getJson('api/v1/app/version-policy?platform=android&version=5.9.9')->assertOk()->assertExactJson([
            'platform' => 'android', 'minimum' => '6.0.0', 'latest' => '6.2.0',
            'store_url' => 'https://play.google.com/store/apps/details?id=com.tucbook.app', 'force_update' => true, 'update_available' => true,
        ]);
        $this->getJson('api/v1/app/version-policy?platform=android&version=6.0.0')->assertOk()->assertJsonPath('force_update', false)->assertJsonPath('update_available', true);
        $this->getJson('api/v1/app/version-policy?platform=android&version=6.10.0')->assertOk()->assertJsonPath('force_update', false)->assertJsonPath('update_available', false);
    }

    public function test_force_flag_forces_every_version_and_other_platform_is_independent(): void
    {
        $this->policy(['force_update' => true]);
        $this->getJson('api/v1/app/version-policy?platform=android&version=9.9.9')->assertOk()->assertJsonPath('force_update', true);

        // iOS defaults: no minimum, no flag, no store url yet (listing not live)
        $this->getJson('api/v1/app/version-policy?platform=ios&version=1.0.0')->assertOk()
            ->assertJsonPath('force_update', false)->assertJsonPath('minimum', '0.0.0')->assertJsonPath('store_url', null);
    }

    public function test_version_policy_without_version_reports_only_the_policy(): void
    {
        $this->policy();
        $this->getJson('api/v1/app/version-policy?platform=android')->assertOk()->assertJsonPath('force_update', false)->assertJsonPath('update_available', false);
    }

    public function test_version_policy_is_rate_limited_per_client(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('api/v1/app/version-policy?platform=ios')->assertOk();
        }
        $this->getJson('api/v1/app/version-policy?platform=ios')->assertStatus(429);
    }

    public function test_slim_bootstrap_is_smaller_and_keeps_what_the_app_needs(): void
    {
        $user = User::find(1);
        $company = $user->companies()->first();
        $h = $this->actAs($user, $company);

        $full = $h->getJson('api/v1/bootstrap')->assertOk();
        $slim = $h->getJson('api/v1/bootstrap?slim=1')->assertOk();

        $this->assertEquals(array_diff_key($full->json('current_company'), ['roles' => 1]), $slim->json('current_company'));
        $this->assertArrayNotHasKey('roles', $slim->json('current_company'));
        foreach (['current_user', 'current_user_abilities', 'companies', 'current_company_settings', 'current_company_currency', 'module_states', 'current_user_settings'] as $key) {
            $slim->assertJsonStructure([$key]);
            $this->assertEquals($full->json($key), $slim->json($key), $key);
        }
        foreach (['main_menu', 'setting_menu', 'config', 'global_settings', 'modules'] as $dropped) {
            $this->assertArrayHasKey($dropped, $full->json());
            $this->assertArrayNotHasKey($dropped, $slim->json());
        }
        $this->assertLessThan(strlen($full->getContent()), strlen($slim->getContent()));

        // slimming never widens access: another tenant's header is still refused
        [$b] = $this->makeTenant('Tenant B Co', 'b-owner@example.com');
        $this->actingAs($b, 'sanctum');
        $this->withHeaders(['company' => $company->id])->getJson('api/v1/bootstrap?slim=1')->assertStatus(403);

        if ($out = getenv('BOOTSTRAP_SIZE_OUT')) {
            $parts = array_map(function ($v) {
                return strlen(json_encode($v));
            }, $full->json());
            arsort($parts);
            file_put_contents($out, 'full='.strlen($full->getContent()).' slim='.strlen($slim->getContent()).' per-key='.json_encode($parts)."\n", FILE_APPEND);
        }
    }
}
