<?php

namespace Tests\Unit\Generated;

use Crater\Models\User;
use Crater\Support\Rbac\Rbac;
use Crater\Support\Rbac\RoleTemplates;
use Illuminate\Http\Request;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Silber\Bouncer\Database\Role;
use Tests\Support\SqliteTestCase;

/** Granular RBAC: ability catalogue consistency, request -> action mapping, owner bypass, role templates (additive), legacy fallback. */
class RbacTest extends SqliteTestCase
{
    private function company(): array
    {
        $uid = $this->row('users', ['name' => 'Owner', 'email' => 'o@x.com', 'password' => 'x']);
        $cid = $this->row('companies', ['name' => 'Co', 'slug' => 'co', 'owner_id' => $uid]);
        $this->row('user_company', ['user_id' => $uid, 'company_id' => $cid]);
        $mid = $this->row('users', ['name' => 'Member', 'email' => 'm@x.com', 'password' => 'x']);
        $this->row('user_company', ['user_id' => $mid, 'company_id' => $cid]);
        request()->headers->set('company', (string) $cid);
        Bouncer::scope()->to($cid);

        return [User::find($uid), User::find($mid), $cid];
    }

    private function memberWith(string $role, User $member, int $cid): User
    {
        RoleTemplates::seed($cid);
        Bouncer::scope()->to($cid);
        $member->assign($role);
        Bouncer::refresh();

        return $member->fresh();
    }

    public function test_every_module_ability_is_in_the_role_editor_catalogue_with_valid_dependencies(): void
    {
        $catalogue = array_column(config('abilities.abilities'), null, 'ability');

        foreach (Rbac::moduleAbilities() as $ability) {
            $this->assertArrayHasKey($ability, $catalogue, $ability.' missing from config/abilities.php');
            $this->assertNull($catalogue[$ability]['model']);
            foreach ($catalogue[$ability]['depends_on'] ?? [] as $dep) {
                $this->assertArrayHasKey($dep, $catalogue, $ability.' depends on unknown '.$dep);
            }
        }

        $this->assertCount(count(array_unique(array_column(config('abilities.abilities'), 'ability'))), config('abilities.abilities'), 'duplicate ability keys');

        foreach (config('rbac.templates') as $name => $template) {
            foreach (RoleTemplates::grants($template) as [$ability]) {
                $this->assertArrayHasKey($ability, $catalogue, $name.' grants unknown ability '.$ability);
            }
        }
    }

    public function test_request_verbs_map_to_actions(): void
    {
        $map = [
            ['GET', 'api/v1/accounting/accounts', 'view'],
            ['GET', 'api/v1/audit-logs/export', 'export'],
            ['POST', 'api/v1/accounting/accounts', 'create'],
            ['PUT', 'api/v1/accounting/accounts/3', 'edit'],
            ['DELETE', 'api/v1/purchases/bills/3', 'delete'],
            ['POST', 'api/v1/accounting/journal-entries/3/void', 'approve'],
            ['POST', 'api/v1/accounting/journal-entries/3/reverse', 'approve'],
            ['POST', 'api/v1/purchases/bills/3/receive', 'approve'],
            ['POST', 'api/v1/accounting/bank-transactions/3/categorize', 'approve'],
            ['POST', 'api/v1/accounting/bank-transactions/3/ignore', 'create'],
        ];

        foreach ($map as [$method, $uri, $action]) {
            $this->assertSame($action, Rbac::actionFor(Request::create('/'.$uri, $method)), $method.' '.$uri);
        }
    }

    public function test_owner_always_passes_and_unknown_actions_never_do_for_others(): void
    {
        [$owner, $member, $cid] = $this->company();

        foreach (array_keys(config('rbac.modules')) as $module) {
            foreach (config('rbac.actions') as $action) {
                $this->assertTrue(Rbac::allows($owner, $module, $action), "owner $module.$action");
                $this->assertFalse(Rbac::allows($member, $module, $action), "member without a role $module.$action");
            }
        }

        $this->assertFalse(Rbac::allows(null, 'accounting', 'view'));
        // audit-log has no create action: even a hand-granted ability does not open it
        Bouncer::allow($member)->to('create-audit-log');
        $this->assertFalse(Rbac::allows($member, 'audit-log', 'create'));
    }

    public function test_templates_are_seeded_additively_and_idempotently(): void
    {
        [, , $cid] = $this->company();

        $first = RoleTemplates::seed($cid);
        $this->assertSame(['owner', 'admin', 'accountant', 'viewer', 'auditor', 'sales'], array_keys($first));
        $this->assertSame(['created'], array_values(array_unique($first)));

        $second = RoleTemplates::seed($cid);
        $this->assertSame(['kept'], array_values(array_unique($second)), 'existing roles are left alone');
        $this->assertSame(6, Role::where('scope', $cid)->count());

        // an owner-tuned role survives a plain re-seed and only gains abilities on --refresh
        $viewer = Role::where('name', 'viewer')->where('scope', $cid)->first();
        Bouncer::disallow($viewer)->to('view-banking');
        Bouncer::refresh();
        RoleTemplates::seed($cid);
        $this->assertFalse($viewer->getAbilities()->contains('name', 'view-banking'));

        RoleTemplates::seed($cid, true);
        Bouncer::refresh();
        $this->assertTrue(Role::find($viewer->id)->getAbilities()->contains('name', 'view-banking'));
    }

    public function test_another_company_is_not_touched(): void
    {
        [, , $cid] = $this->company();
        $other = $this->row('companies', ['name' => 'Other', 'slug' => 'other', 'owner_id' => 1]);

        RoleTemplates::seed($cid);

        $this->assertSame(0, Role::where('scope', $other)->count());
    }

    public function test_role_matrix(): void
    {
        [, $member, $cid] = $this->company();

        $accountant = $this->memberWith('accountant', $member, $cid);
        foreach (['accounting', 'purchases', 'banking'] as $m) {
            foreach (['view', 'create', 'edit', 'approve', 'export'] as $a) {
                $this->assertTrue(Rbac::allows($accountant, $m, $a), "accountant $m.$a");
            }
            $this->assertFalse(Rbac::allows($accountant, $m, 'delete'), "accountant cannot delete in $m");
        }
        $this->assertFalse(Rbac::allows($accountant, 'audit-log', 'view'));
        $this->assertFalse(Rbac::allows($accountant, 'privacy', 'view'));
    }

    public function test_viewer_auditor_sales_and_admin(): void
    {
        config(['rbac.legacy_fallback' => false]); // the fallback would let view-audit-log open export
        [, $member, $cid] = $this->company();
        RoleTemplates::seed($cid);
        Bouncer::scope()->to($cid);

        $check = function (string $role, array $expect) use ($member, $cid) {
            foreach ($member->roles()->get() as $r) {
                $member->retract($r->name);
            }
            $member->assign($role);
            Bouncer::refresh();
            $user = $member->fresh();
            foreach ($expect as $key => $allowed) {
                [$module, $action] = explode('.', $key);
                $this->assertSame($allowed, Rbac::allows($user, $module, $action), "$role $key");
            }

            return $user;
        };

        $check('viewer', ['accounting.view' => true, 'accounting.create' => false, 'banking.view' => true, 'purchases.edit' => false, 'audit-log.view' => false, 'privacy.view' => false]);
        $check('auditor', ['accounting.view' => true, 'accounting.export' => true, 'accounting.edit' => false, 'audit-log.view' => true, 'audit-log.export' => true, 'purchases.approve' => false, 'privacy.view' => true]);
        $sales = $check('sales', ['accounting.view' => false, 'purchases.view' => false, 'banking.view' => false, 'audit-log.view' => false]);
        $this->assertTrue($sales->can('create-invoice', \Crater\Models\Invoice::class));
        $this->assertFalse($sales->can('delete-invoice', \Crater\Models\Invoice::class));
        $check('admin', ['accounting.delete' => true, 'audit-log.view' => true, 'audit-log.export' => false, 'privacy.edit' => true, 'privacy.approve' => false]);
        $check('owner', ['accounting.delete' => true, 'audit-log.export' => true, 'privacy.approve' => true]);
    }

    public function test_viewer_template_does_not_leak_module_view_abilities_through_the_view_wildcard(): void
    {
        $viewer = array_column(RoleTemplates::grants(config('rbac.templates.viewer')), 0);

        $this->assertContains('view-customer', $viewer);
        $this->assertContains('view-accounting', $viewer, 'from modules');
        $this->assertNotContains('view-audit-log', $viewer, 'the view-* wildcard must not grant module abilities');
        $this->assertNotContains('view-privacy', $viewer);
    }

    public function test_legacy_auditor_keeps_banking_read_and_audit_export_only_while_the_fallback_is_on(): void
    {
        [, $member, $cid] = $this->company();
        Bouncer::allow($member)->to('view-accounting');
        Bouncer::allow($member)->to('view-audit-log');
        Bouncer::refresh();
        $member = $member->fresh();

        config(['rbac.legacy_fallback' => true]);
        $this->assertTrue(Rbac::allows($member, 'banking', 'view'));
        $this->assertTrue(Rbac::allows($member, 'audit-log', 'export'));
        $this->assertFalse(Rbac::allows($member, 'banking', 'create'));
        $this->assertFalse(Rbac::allows($member, 'purchases', 'view'), 'purchases was owner-only before; no fallback');

        config(['rbac.legacy_fallback' => false]);
        $this->assertFalse(Rbac::allows($member, 'banking', 'view'));
        $this->assertFalse(Rbac::allows($member, 'audit-log', 'export'));
    }

    public function test_policy_gates_follow_the_module_abilities(): void
    {
        [$owner, $member, $cid] = $this->company();
        $policy = new \Crater\Policies\SettingsPolicy();

        $this->assertTrue($policy->manageAccounting($owner));
        $this->assertTrue($policy->managePurchases($owner));
        $this->assertTrue($policy->exportAuditLog($owner));
        $this->assertFalse($policy->manageAccounting($member));

        Bouncer::allow($member)->to('edit-accounting');
        Bouncer::refresh();
        $member = $member->fresh();
        $this->assertTrue($policy->manageAccounting($member));
        $this->assertFalse($policy->managePurchases($member));
    }
}
