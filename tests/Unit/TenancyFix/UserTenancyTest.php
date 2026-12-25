<?php

namespace Tests\Unit\TenancyFix;

use Crater\Http\Requests\UserRequest;
use Crater\Models\User;
use Crater\Policies\UserPolicy;
use Silber\Bouncer\Database\Role;

/** F1 / P0-1: user listing, policy and UserRequest company/role validation. */
class UserTenancyTest extends TenancyTestCase
{
    private function role(int $companyId, string $name = 'viewer'): void
    {
        \DB::table('roles')->insert(['name' => $name, 'title' => $name, 'scope' => $companyId, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function request(array $companies, int $actor, string $method = 'POST'): UserRequest
    {
        $req = UserRequest::create('/x', $method, [
            'name' => 'N', 'email' => 'new@x.com', 'password' => 'Str0ng!Passw0rd#', 'companies' => $companies,
        ]);
        $req->setUserResolver(fn () => $this->user($actor));
        $req->headers->set('company', (string) $this->ca);
        $req->setValidator(\Validator::make($req->all(), ['name' => 'required', 'email' => 'required', 'password' => 'required', 'companies' => 'required']));

        return $req;
    }

    private function passes(UserRequest $req, string $key): bool
    {
        return ! \Validator::make($req->all(), $req->rules())->errors()->has($key);
    }

    public function test_scope_where_company_member_hides_other_tenants_users(): void
    {
        $this->assertSame([$this->ua], User::whereCompanyMember()->pluck('id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame([$this->ub], User::whereCompanyMember($this->cb)->pluck('id')->map(fn ($i) => (int) $i)->all());
    }

    public function test_user_policy_blocks_users_outside_current_company(): void
    {
        $p = new UserPolicy();
        $owner = $this->user($this->ua);
        $foreignUser = $this->user($this->ub);
        $this->assertTrue($p->view($owner, $owner));
        foreach (['view', 'update', 'delete', 'restore', 'forceDelete', 'invite'] as $ability) {
            $this->assertFalse($p->$ability($owner, $foreignUser), "$ability on a user of another company");
        }
    }

    public function test_request_rejects_company_the_actor_does_not_own(): void
    {
        $this->role($this->ca);
        $this->role($this->cb);

        $own = $this->request([['id' => $this->ca, 'role' => 'viewer']], $this->ua);
        $this->assertTrue($this->passes($own, 'companies.0.id'));

        $foreign = $this->request([['id' => $this->cb, 'role' => 'viewer']], $this->ua);
        $this->assertFalse($this->passes($foreign, 'companies.0.id'), 'company B is not owned by A');

        $missing = $this->request([['id' => 9999, 'role' => 'viewer']], $this->ua);
        $this->assertFalse($this->passes($missing, 'companies.0.id'));
    }

    public function test_request_rejects_role_that_is_not_a_role_of_that_company(): void
    {
        $this->role($this->ca, 'viewer');
        $this->role($this->cb, 'secret-role');

        $this->assertTrue($this->passes($this->request([['id' => $this->ca, 'role' => 'viewer']], $this->ua), 'companies.0.role'));
        $this->assertFalse($this->passes($this->request([['id' => $this->ca, 'role' => 'secret-role']], $this->ua), 'companies.0.role'));
        $this->assertFalse($this->passes($this->request([['id' => $this->ca, 'role' => 'nonexistent']], $this->ua), 'companies.0.role'));
    }

    public function test_create_and_update_never_touch_memberships_in_unowned_companies(): void
    {
        $this->role($this->ca, 'viewer');
        $this->role($this->cb, 'viewer');

        \Crater\Models\CompanySetting::setSettings(['language' => 'en'], $this->ca);

        // Bypass validation (defence in depth): foreign company id in payload must be ignored by the sync.
        $req = $this->request([['id' => $this->ca, 'role' => 'viewer'], ['id' => $this->cb, 'role' => 'viewer']], $this->ua);
        $user = User::createFromRequest($req);
        $this->assertSame([$this->ca], $user->companies()->pluck('companies.id')->map(fn ($i) => (int) $i)->all());

        // A user that is also a member of B keeps that membership when A's owner edits them.
        $this->row('user_company', ['user_id' => $user->id, 'company_id' => $this->cb]);
        $user->updateFromRequest($this->request([['id' => $this->ca, 'role' => 'viewer']], $this->ua, 'PUT'));
        $ids = $user->companies()->pluck('companies.id')->map(fn ($i) => (int) $i)->sort()->values()->all();
        $this->assertSame([$this->ca, $this->cb], $ids);
    }
}
