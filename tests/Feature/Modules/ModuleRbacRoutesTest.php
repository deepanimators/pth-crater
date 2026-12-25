<?php

namespace Tests\Feature\Modules;

use Crater\Models\User;
use Crater\Support\Rbac\RoleTemplates;
use Silber\Bouncer\BouncerFacade;
use Tests\Unit\ModulesExtra\Support\PlatformTestCase;

/**
 * Granular RBAC over HTTP: Accounting / Purchases / Banking / Audit controllers now check <action>-<module> instead of "owner only".
 * Owners keep full access; members need a role (templates: Accountant, Viewer, Auditor, Admin, Sales ...).
 */
class ModuleRbacRoutesTest extends PlatformTestCase
{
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

    private function status(User $user, string $method, string $uri, array $body = []): int
    {
        return $this->apiAs($user, 1, $method, $uri, $body)->getStatusCode();
    }

    public function test_owner_is_unchanged(): void
    {
        foreach (['accounting/accounts', 'accounting/bank-accounts', 'purchases/vendors', 'audit-logs', 'audit-logs/export'] as $path) {
            $this->assertSame(200, $this->status($this->userA, 'GET', "/api/v1/$path"), $path);
        }
        $this->assertSame(422, $this->status($this->userA, 'POST', '/api/v1/accounting/accounts', []), 'owner reaches validation');
    }

    public function test_member_without_a_role_is_refused_everywhere(): void
    {
        $member = $this->makeMember($this->companyA);

        foreach (['accounting/accounts', 'accounting/bank-accounts', 'purchases/vendors', 'audit-logs', 'audit-logs/export'] as $path) {
            $this->assertSame(403, $this->status($member, 'GET', "/api/v1/$path"), $path);
        }
    }

    public function test_viewer_reads_but_cannot_write(): void
    {
        $viewer = $this->memberAs('viewer', 'viewer@example.com');

        $this->assertSame(200, $this->status($viewer, 'GET', '/api/v1/accounting/accounts'));
        $this->assertSame(200, $this->status($viewer, 'GET', '/api/v1/accounting/bank-accounts'));
        $this->assertSame(200, $this->status($viewer, 'GET', '/api/v1/purchases/vendors'));
        $this->assertSame(403, $this->status($viewer, 'POST', '/api/v1/accounting/accounts', ['code' => '1', 'name' => 'x', 'type' => 'asset']));
        $this->assertSame(403, $this->status($viewer, 'POST', '/api/v1/purchases/vendors', ['name' => 'v']));
        $this->assertSame(403, $this->status($viewer, 'POST', '/api/v1/accounting/bank-accounts', ['name' => 'b']));
        $this->assertSame(403, $this->status($viewer, 'GET', '/api/v1/audit-logs'), 'viewer has no audit access');
    }

    public function test_accountant_can_create_edit_and_approve_but_not_delete_or_see_the_audit_log(): void
    {
        $acct = $this->memberAs('accountant', 'acct@example.com');

        $this->assertSame(422, $this->status($acct, 'POST', '/api/v1/accounting/accounts', []), 'create passes the gate, fails validation');
        $this->assertSame(404, $this->status($acct, 'PUT', '/api/v1/purchases/vendors/99999', ['name' => 'x']), 'edit passes the gate');
        $this->assertNotSame(403, $this->status($acct, 'POST', '/api/v1/accounting/journal-entries/99999/void', ['reason' => 'x']), 'approve passes the gate');
        $this->assertSame(403, $this->status($acct, 'DELETE', '/api/v1/purchases/vendors/99999'), 'no delete-purchases');
        $this->assertSame(403, $this->status($acct, 'DELETE', '/api/v1/accounting/accounts/99999'), 'no delete-accounting');
        $this->assertSame(403, $this->status($acct, 'GET', '/api/v1/audit-logs'));
    }

    public function test_sales_has_no_access_to_the_finance_modules(): void
    {
        $sales = $this->memberAs('sales', 'sales@example.com');

        foreach (['accounting/accounts', 'accounting/bank-accounts', 'purchases/vendors', 'audit-logs'] as $path) {
            $this->assertSame(403, $this->status($sales, 'GET', "/api/v1/$path"), $path);
        }
    }

    public function test_auditor_reads_and_exports_the_audit_log_but_cannot_write(): void
    {
        $auditor = $this->memberAs('auditor', 'auditor@example.com');

        $this->assertSame(200, $this->status($auditor, 'GET', '/api/v1/audit-logs'));
        $this->assertSame(200, $this->status($auditor, 'GET', '/api/v1/audit-logs/export'));
        $this->assertSame(200, $this->status($auditor, 'GET', '/api/v1/accounting/accounts'));
        $this->assertSame(403, $this->status($auditor, 'POST', '/api/v1/accounting/accounts', ['code' => '1', 'name' => 'x', 'type' => 'asset']));
    }

    public function test_audit_export_needs_its_own_ability_unless_the_legacy_fallback_is_on(): void
    {
        $admin = $this->memberAs('admin', 'admin@example.com'); // view-audit-log, no export-audit-log

        $this->assertSame(200, $this->status($admin, 'GET', '/api/v1/audit-logs'));
        $this->assertSame(403, $this->status($admin, 'GET', '/api/v1/audit-logs/export'));

        config(['rbac.legacy_fallback' => true]); // pre-RBAC auditors (view-audit-log only) keep exporting until their role is refreshed
        $this->assertSame(200, $this->status($admin, 'GET', '/api/v1/audit-logs/export'));
    }

    public function test_a_role_from_another_company_grants_nothing_here(): void
    {
        $member = $this->makeMember($this->companyB, 'cross@example.com');
        RoleTemplates::seed(2);
        BouncerFacade::scope()->to(2);
        $member->assign('accountant');
        BouncerFacade::refresh();
        $member->companies()->attach(1);

        $this->assertSame(403, $this->status($member->fresh(), 'GET', '/api/v1/accounting/accounts'));
    }

    public function test_role_editor_lists_the_new_abilities(): void
    {
        $res = $this->apiAs($this->userA, 1, 'GET', '/api/v1/abilities');
        $this->assertSame(200, $res->getStatusCode());
        $keys = array_column($res->json('abilities'), 'ability');

        foreach (['create-accounting', 'approve-banking', 'export-purchases', 'export-audit-log', 'view-privacy'] as $key) {
            $this->assertContains($key, $keys);
        }
    }
}
