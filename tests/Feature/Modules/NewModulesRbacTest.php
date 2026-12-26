<?php

namespace Tests\Feature\Modules;

use Crater\Models\User;
use Crater\Support\Rbac\Rbac;
use Crater\Support\Rbac\RoleTemplates;
use Silber\Bouncer\BouncerFacade;
use Tests\Unit\ModulesExtra\Support\PlatformTestCase;

/**
 * RBAC for the marketplace modules (inventory, ai-assistant, gst-compliance, approvals, tally-import, payment-links, public-api):
 * abilities are in the role editor catalogue and the role templates, the owner keeps full access, a member without the ability gets 403.
 */
class NewModulesRbacTest extends PlatformTestCase
{
    /** module => [read uri, write method, write uri] */
    private const ROUTES = [
        'inventory' => ['/api/v1/inventory/warehouses', 'POST', '/api/v1/inventory/warehouses'],
        'ai-assistant' => ['/api/v1/ai/usage', 'POST', '/api/v1/ai/proposals/1/reject'],
        'gst-compliance' => ['/api/v1/gst-compliance/outbox', 'POST', '/api/v1/gst-compliance/credentials/test'],
        'approvals' => ['/api/v1/approvals/rules', 'POST', '/api/v1/approvals/rules'],
        'tally-import' => ['/api/v1/tally-import/batches', 'POST', '/api/v1/tally-import/batches'],
        'payment-links' => ['/api/v1/payment-links/settings', 'PUT', '/api/v1/payment-links/settings'],
        'public-api' => ['/api/v1/public-api/keys', 'POST', '/api/v1/public-api/keys'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->grandfather([1, 2]);
        config(['rbac.legacy_fallback' => false]);
    }

    private function memberAs(string $role, string $email): User
    {
        $member = $this->makeMember($this->companyA, $email);
        RoleTemplates::seed(1);
        BouncerFacade::scope()->to(1);
        $member->assign($role);
        BouncerFacade::refresh();

        return $member->fresh();
    }

    private function status(User $user, string $method, string $uri): int
    {
        return $this->apiAs($user, 1, $method, $uri, [])->getStatusCode();
    }

    public function test_abilities_are_registered_in_the_catalogue_and_rbac_modules(): void
    {
        $catalogue = array_column(config('abilities.abilities'), 'ability');
        foreach (array_keys(self::ROUTES) as $module) {
            $this->assertArrayHasKey($module, config('rbac.modules'));
            $this->assertContains('view-'.$module, $catalogue, $module.' is not grantable in the role editor');
        }
        $this->assertContains('view-inventory', Rbac::moduleAbilities());
        $this->assertContains('create-public-api', Rbac::moduleAbilities());
    }

    public function test_owner_keeps_full_access(): void
    {
        foreach (self::ROUTES as $module => [$read, $method, $write]) {
            $this->assertNotSame(403, $this->status($this->userA, 'GET', $read), $module.' read');
            $this->assertNotSame(403, $this->status($this->userA, $method, $write), $module.' write');
        }
    }

    public function test_member_without_the_ability_gets_403_everywhere(): void
    {
        $member = $this->makeMember($this->companyA);

        foreach (self::ROUTES as $module => [$read, $method, $write]) {
            $this->assertSame(403, $this->status($member, 'GET', $read), $module.' read');
            $this->assertSame(403, $this->status($member, $method, $write), $module.' write');
        }
    }

    public function test_admin_template_is_granted_the_modules_but_only_reads_the_public_api(): void
    {
        $admin = $this->memberAs('admin', 'admin@example.com');

        foreach (['inventory', 'ai-assistant', 'gst-compliance', 'approvals', 'tally-import', 'payment-links'] as $module) {
            [$read, $method, $write] = self::ROUTES[$module];
            $this->assertNotSame(403, $this->status($admin, 'GET', $read), $module.' read');
            $this->assertNotSame(403, $this->status($admin, $method, $write), $module.' write');
        }
        $this->assertNotSame(403, $this->status($admin, 'GET', '/api/v1/public-api/keys'));
        $this->assertSame(403, $this->status($admin, 'POST', '/api/v1/public-api/keys'), 'API keys are not an admin default');
    }

    public function test_viewer_and_sales_templates_are_read_only_where_granted(): void
    {
        $viewer = $this->memberAs('viewer', 'viewer@example.com');
        $this->assertNotSame(403, $this->status($viewer, 'GET', '/api/v1/inventory/warehouses'));
        $this->assertSame(403, $this->status($viewer, 'POST', '/api/v1/inventory/warehouses'));
        $this->assertSame(403, $this->status($viewer, 'GET', '/api/v1/approvals/rules'));
        $this->assertSame(403, $this->status($viewer, 'GET', '/api/v1/tally-import/batches'));

        $sales = $this->memberAs('sales', 'sales@example.com');
        $this->assertNotSame(403, $this->status($sales, 'GET', '/api/v1/payment-links/settings'));
        $this->assertSame(403, $this->status($sales, 'PUT', '/api/v1/payment-links/settings'), 'sales may create links but not edit credentials');
        $this->assertSame(403, $this->status($sales, 'GET', '/api/v1/gst-compliance/outbox'));
    }

    public function test_an_admin_can_grant_a_single_ability_to_a_custom_role(): void
    {
        $member = $this->makeMember($this->companyA, 'custom@example.com');
        BouncerFacade::scope()->to(1);
        $role = \Silber\Bouncer\Database\Role::create(['name' => 'ops', 'title' => 'Ops', 'scope' => 1]);
        BouncerFacade::allow($role)->to('view-approvals');
        $member->assign('ops');
        BouncerFacade::refresh();
        $member = $member->fresh();

        $this->assertNotSame(403, $this->status($member, 'GET', '/api/v1/approvals/rules'));
        $this->assertSame(403, $this->status($member, 'POST', '/api/v1/approvals/rules'), 'view does not grant create');
        $this->assertSame(403, $this->status($member, 'GET', '/api/v1/inventory/warehouses'), 'abilities are per module');
    }

    public function test_the_legacy_manage_abilities_keep_working_while_the_fallback_is_on(): void
    {
        config(['rbac.legacy_fallback' => true]);
        $member = $this->makeMember($this->companyA, 'legacy@example.com');
        BouncerFacade::scope()->to(1);
        BouncerFacade::allow($member)->to('manage inventory');
        BouncerFacade::refresh();
        $member = $member->fresh();

        $this->assertNotSame(403, $this->status($member, 'POST', '/api/v1/inventory/warehouses'));
        $this->assertNotSame(403, $this->status($member, 'GET', '/api/v1/inventory/warehouses'));
        config(['rbac.legacy_fallback' => false]);
        $this->assertSame(403, $this->status($member, 'POST', '/api/v1/inventory/warehouses'));
    }

    public function test_other_companys_members_are_still_refused_by_the_company_middleware(): void
    {
        $this->assertSame(403, $this->apiAs($this->userB, 1, 'GET', '/api/v1/inventory/warehouses')->getStatusCode());
    }
}
