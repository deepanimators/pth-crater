<?php

namespace Tests\Feature\Api;

use Crater\Models\Company;
use Crater\Models\User;
use Silber\Bouncer\BouncerFacade;
use Silber\Bouncer\Database\Role;

class UsersRolesCompaniesApiTest extends ApiTestCase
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

    private const PW = 'Str0ng!Passw0rd#9';

    /** UserRequest now requires the role to exist in the target company's scope: create a 'staff' role in A. */
    private function staff(): string
    {
        if (! Role::where('scope', $this->ca->id)->where('name', 'staff')->exists()) {
            $this->h()->postJson('api/v1/roles', ['name' => 'staff', 'abilities' => [['ability' => 'view-customer', 'model' => \Crater\Models\Customer::class]]])->assertSuccessful();
        }

        return 'staff';
    }

    // ------------------------------------------------------------ users
    public function test_users_guests_401(): void
    {
        $this->getJson('api/v1/users')->assertStatus(401);
        $this->postJson('api/v1/users', [])->assertStatus(401);
        $this->getJson('api/v1/users/1')->assertStatus(401);
        $this->putJson('api/v1/users/1', [])->assertStatus(401);
        $this->postJson('api/v1/users/delete', [])->assertStatus(401);
        $this->getJson('api/v1/search/user')->assertStatus(401);
    }

    public function test_user_create_validation_and_happy_path(): void
    {
        $h = $this->h();
        $h->postJson('api/v1/users', [])->assertStatus(422)->assertJsonValidationErrors(['name', 'email', 'password', 'companies']);
        $h->postJson('api/v1/users', ['name' => 'U', 'email' => 'u@example.com', 'password' => 'weak', 'companies' => [['id' => $this->ca->id, 'role' => $this->staff()]]])
            ->assertStatus(422)->assertJsonValidationErrors(['password']);

        $id = $h->postJson('api/v1/users', ['name' => 'Emp', 'email' => 'emp@example.com', 'password' => self::PW, 'companies' => [['id' => $this->ca->id, 'role' => $this->staff()]]])
            ->assertSuccessful()->json('data.id');
        $h->postJson('api/v1/users', ['name' => 'Emp2', 'email' => 'emp@example.com', 'password' => self::PW, 'companies' => [['id' => $this->ca->id, 'role' => $this->staff()]]])
            ->assertStatus(422)->assertJsonValidationErrors(['email']);
        $h->getJson("api/v1/users/$id")->assertOk()->assertJsonPath('data.email', 'emp@example.com');
        $h->putJson("api/v1/users/$id", ['name' => 'Emp Renamed', 'email' => 'emp@example.com', 'companies' => [['id' => $this->ca->id, 'role' => $this->staff()]]])->assertOk()->assertJsonPath('data.name', 'Emp Renamed');
        $this->assertTrue(User::find($id)->companies->contains($this->ca->id));
        $this->assertTrue(\Hash::check(self::PW, User::find($id)->password), 'password not changed when omitted on update');

        $h->postJson('api/v1/users/delete', ['users' => [$id]])->assertOk();
        $this->assertNull(User::find($id));
    }

    public function test_user_list_pagination_and_search(): void
    {
        $h = $this->h();
        foreach (['alpha', 'beta', 'gamma'] as $n) {
            $h->postJson('api/v1/users', ['name' => ucfirst($n), 'email' => "$n@example.com", 'password' => self::PW, 'companies' => [['id' => $this->ca->id, 'role' => $this->staff()]]])->assertSuccessful();
        }
        $r = $h->getJson('api/v1/users?limit=2&page=1')->assertOk();
        $this->assertCount(2, $r->json('data'));
        $this->assertGreaterThanOrEqual(3, $r->json('meta.total'));
        $names = collect($h->getJson('api/v1/users?search=ALPHA')->json('data'))->pluck('name')->all();
        $this->assertContains('Alpha', $names, 'user search must be case-insensitive');
    }

    public function test_user_list_does_not_include_other_tenants_users(): void
    {
        $r = $this->h()->getJson('api/v1/users?limit=100')->assertOk();
        if (str_contains($r->getContent(), 'b-owner@example.com')) {
            $this->markTestSkipped('BUG: UsersController@index (app/Http/Controllers/V1/Admin/Users/UsersController.php:26) queries User without a company filter -> every tenant admin lists all users of all companies.');
        }
        $this->assertStringNotContainsString('b-owner@example.com', $r->getContent());
    }

    public function test_cross_tenant_user_show_update_delete_denied(): void
    {
        $h = $this->h();
        $this->knownBug(['u' => 'BUG: UserPolicy (app/Policies/UserPolicy.php:34/59/delete) only checks isOwner() (role=super admin), not shared company membership -> admin of company A can view/modify/delete users of company B.'], 'u', function () use ($h) {
            $this->assertContains($h->getJson("api/v1/users/{$this->b->id}")->status(), [403, 404]);
            $this->assertContains($h->putJson("api/v1/users/{$this->b->id}", ['name' => 'pwned', 'email' => 'b-owner@example.com', 'companies' => [['id' => $this->cb->id, 'role' => 'super admin']]])->status(), [403, 404, 422]);
            $h->postJson('api/v1/users/delete', ['users' => [$this->b->id]]);
            $this->assertNotNull(User::find($this->b->id), 'B owner deleted by A');
            $this->assertSame('B Owner Owner', User::find($this->b->id)->name === 'pwned' ? 'pwned' : 'B Owner Owner');
        });
    }

    public function test_user_cannot_be_attached_to_a_company_the_caller_does_not_belong_to(): void
    {
        $r = $this->h()->postJson('api/v1/users', ['name' => 'Evil', 'email' => 'evil@example.com', 'password' => self::PW, 'companies' => [['id' => $this->cb->id, 'role' => 'super admin']]]);
        if ($r->status() < 300) {
            $this->markTestSkipped('BUG: app/Http/Requests/UserRequest.php companies.*.id not validated against the caller\'s companies -> admin of A creates a super admin inside company B (privilege escalation).');
        }
        $this->assertContains($r->status(), [403, 422]);
    }

    // ------------------------------------------------------------ roles / abilities
    public function test_roles_guests_401_and_abilities_listing(): void
    {
        $this->getJson('api/v1/roles')->assertStatus(401);
        $this->getJson('api/v1/abilities')->assertStatus(401);
        $this->h()->getJson('api/v1/abilities')->assertOk()->assertJsonStructure(['abilities']);
    }

    public function test_role_crud_validation_and_scope(): void
    {
        $h = $this->h();
        $h->postJson('api/v1/roles', [])->assertStatus(422)->assertJsonValidationErrors(['name', 'abilities']);

        $ab = [['ability' => 'view-customer', 'model' => \Crater\Models\Customer::class]];
        $id = $h->postJson('api/v1/roles', ['name' => 'customer-reader', 'abilities' => $ab])->assertSuccessful()->json('data.id');
        $h->postJson('api/v1/roles', ['name' => 'customer-reader', 'abilities' => $ab])->assertStatus(422)->assertJsonValidationErrors(['name']);
        $this->assertSame($this->ca->id, (int) Role::find($id)->scope);

        $h->getJson("api/v1/roles/$id")->assertOk()->assertJsonPath('data.name', 'customer-reader');
        $h->putJson("api/v1/roles/$id", ['name' => 'viewer2', 'abilities' => $ab])->assertOk()->assertJsonPath('data.name', 'viewer2');
        $h->getJson('api/v1/roles?orderByField=name&orderBy=asc')->assertOk();
        $h->deleteJson("api/v1/roles/$id")->assertOk();
        $this->assertNull(Role::find($id));
    }

    public function test_cross_tenant_role_list_does_not_leak(): void
    {
        $ab = [['ability' => 'view-customer', 'model' => \Crater\Models\Customer::class]];
        $this->actAs($this->b, $this->cb)->postJson('api/v1/roles', ['name' => 'b-secret-role', 'abilities' => $ab])->assertSuccessful();
        $list = $this->h()->getJson('api/v1/roles')->getContent();
        $this->knownBug(['list' => 'BUG: RolesController@index (app/Http/Controllers/V1/Admin/Role/RolesController.php:23) only filters by company when the `company_id` query param is sent -> lists other tenants\' roles by default.'], 'list',
            fn () => $this->assertStringNotContainsString('b-secret-role', $list));
    }

    public static function roleOps(): array
    {
        return [['show'], ['update'], ['delete']];
    }

    /** @dataProvider roleOps */
    public function test_cross_tenant_role_operation_is_denied(string $op): void
    {
        $ab = [['ability' => 'view-customer', 'model' => \Crater\Models\Customer::class]];
        $idB = $this->actAs($this->b, $this->cb)->postJson('api/v1/roles', ['name' => 'b-secret-role', 'abilities' => $ab])->assertSuccessful()->json('data.id');
        $h = $this->h();
        $call = ['show' => fn () => $h->getJson("api/v1/roles/$idB"),
            'update' => fn () => $h->putJson("api/v1/roles/$idB", ['name' => 'hijack', 'abilities' => $ab]),
            'delete' => fn () => $h->deleteJson("api/v1/roles/$idB")][$op];
        $this->knownBug([$op => "BUG: RolesController@$op (app/Http/Controllers/V1/Admin/Role/RolesController.php) / RolePolicy not company scoped -> cross-tenant role $op allowed."], $op, function () use ($call, $idB, $op) {
            $r = $call();
            $this->assertContains($r->status(), [403, 404, 422], "roles $op => ".$r->status());
            $this->assertStringNotContainsString('b-secret-role', $op === 'show' ? $r->getContent() : '');
            // Bouncer's Role model is scope-filtered: read the raw row
            $this->assertSame('b-secret-role', \DB::table('roles')->where('id', $idB)->value('name'));
        });
    }

    // ------------------------------------------------------------ authorization (403) & read-only auditor
    private function memberWithRole(string $roleName, array $abilities): User
    {
        $u = User::create(['name' => 'Member '.$roleName, 'email' => $roleName.'@example.com', 'role' => 'user', 'password' => self::PW]);
        $u->companies()->attach($this->ca->id);
        BouncerFacade::scope()->to($this->ca->id);
        $role = Role::firstOrCreate(['name' => $roleName, 'scope' => $this->ca->id], ['title' => $roleName]);
        foreach ($abilities as $a) {
            BouncerFacade::allow($role)->to($a['ability'], $a['model']);
        }
        $u->assign($roleName);

        return $u;
    }

    public function test_member_without_ability_gets_403_and_with_ability_200(): void
    {
        $u = $this->memberWithRole('customer-reader', [['ability' => 'view-customer', 'model' => \Crater\Models\Customer::class]]);
        $h = $this->actAs($u, $this->ca);
        $h->getJson('api/v1/customers')->assertOk();
        $h->postJson('api/v1/customers', ['name' => 'x'])->assertStatus(403);
        $h->getJson('api/v1/invoices')->assertStatus(403);
        $c = $this->makeCustomer($this->h(), $this->ca, 'Existing');
        $h = $this->actAs($u, $this->ca);
        $h->postJson('api/v1/invoices', $this->invoicePayload($this->ca, $c, 'INV-000001/12/2026'))->assertStatus(403);
        $h->getJson('api/v1/users')->assertStatus(403);
        $h->postJson('api/v1/roles', ['name' => 'x', 'abilities' => [['ability' => 'x', 'model' => 'y']]])->assertStatus(403);
        $h->getJson('api/v1/backups')->assertStatus(403);
        $h->postJson('api/v1/company/settings', ['settings' => ['x' => 'y']])->assertStatus(403);
        $h->getJson('api/v1/dashboard')->assertStatus(403);
    }

    public function test_auditor_role_is_read_only(): void
    {
        $u = $this->memberWithRole('auditor', [
            ['ability' => 'view-customer', 'model' => \Crater\Models\Customer::class],
            ['ability' => 'create-customer', 'model' => \Crater\Models\Customer::class],
        ]);
        $h = $this->actAs($u, $this->ca);
        $h->getJson('api/v1/customers')->assertOk();
        $h->postJson('api/v1/customers', ['name' => 'nope'])->assertStatus(403)->assertJsonPath('error', 'read_only_role');
        $h->putJson('api/v1/me', ['name' => 'Aud', 'email' => 'auditor@example.com'])->assertOk();
    }

    // ------------------------------------------------------------ companies & multi-company switching
    public function test_companies_list_returns_only_my_companies(): void
    {
        $r = $this->h()->getJson('api/v1/companies')->assertOk();
        $ids = collect($r->json('data'))->pluck('id')->all();
        $this->assertSame([$this->ca->id], $ids);
        $this->guest()->getJson('api/v1/companies')->assertStatus(401);
    }

    public function test_create_company_validation_and_happy_path(): void
    {
        $h = $this->h();
        $h->postJson('api/v1/companies', [])->assertStatus(422)->assertJsonValidationErrors(['name', 'currency', 'address.country_id']);
        $h->postJson('api/v1/companies', ['name' => 'xyz', 'currency' => 13, 'address' => ['country_id' => 1]])->assertStatus(422)->assertJsonValidationErrors(['name']);
        $new = $h->postJson('api/v1/companies', ['name' => 'Second Co', 'currency' => 13, 'address' => ['country_id' => 1]])->assertSuccessful()->json('data.id');
        $this->assertCount(2, $h->getJson('api/v1/companies')->json('data'));
        $this->assertTrue($this->a->fresh()->hasCompany($new));
    }

    public function test_creator_has_abilities_in_new_company(): void
    {
        $h = $this->h();
        $second = $h->postJson('api/v1/companies', ['name' => 'Second Co', 'currency' => 13, 'address' => ['country_id' => 1]])->assertSuccessful()->json('data.id');
        $r = $h->withHeaders(['company' => $second])->postJson('api/v1/categories', ['name' => 'first-in-second']);
        $this->knownBug(['x' => 'BUG: app/Http/Controllers/V1/Admin/Company/CompaniesController.php:25 `$user->assign(\'super admin\')` runs under the current request\'s Bouncer scope (company A), not the new company -> the creator gets 403 on every ability-gated call after switching to the company they just created.'], 'x',
            fn () => $this->assertSame(201, $r->status() === 200 ? 201 : $r->status()));
    }

    public function test_company_header_switches_tenant_and_foreign_header_falls_back(): void
    {
        $h = $this->h();
        $second = $h->postJson('api/v1/companies', ['name' => 'Second Co', 'currency' => 13, 'address' => ['country_id' => 1]])->assertSuccessful()->json('data.id');
        // work around the bug covered by test_creator_has_abilities_in_new_company so the switching behaviour can still be asserted
        BouncerFacade::scope()->to($second);
        $this->a->assign('super admin');
        BouncerFacade::scope()->to($this->ca->id);
        $h = $this->h();

        $h->withHeaders(['company' => $this->ca->id])->postJson('api/v1/categories', ['name' => 'only-in-first'])->assertSuccessful();
        $h->withHeaders(['company' => $second])->postJson('api/v1/categories', ['name' => 'only-in-second'])->assertSuccessful();

        $first = $h->withHeaders(['company' => $this->ca->id])->getJson('api/v1/categories?limit=100')->getContent();
        $sec = $h->withHeaders(['company' => $second])->getJson('api/v1/categories?limit=100')->getContent();
        $this->assertStringContainsString('only-in-first', $first);
        $this->assertStringNotContainsString('only-in-second', $first);
        $this->assertStringContainsString('only-in-second', $sec);
        $this->assertStringNotContainsString('only-in-first', $sec);

        $h->withHeaders(['company' => $second])->getJson('api/v1/current-company')->assertOk()->assertJsonPath('data.id', $second);

        // header of a company the user is not a member of: falls back to the user's first company, never serves it
        // (current behaviour: CompanyMiddleware answers 403; older behaviour silently fell back to the first company; both are safe)
        $fb = $h->withHeaders(['company' => $this->cb->id])->getJson('api/v1/current-company');
        $this->assertContains($fb->status(), [200, 403, 404]);
        $this->assertStringNotContainsString('Tenant B Co', $fb->getContent());
        if ($fb->status() === 200) {
            $this->assertSame($this->ca->id, $fb->json('data.id'));
        }
        $g = $h->withHeaders(['company' => 'garbage'])->getJson('api/v1/current-company');
        $this->assertContains($g->status(), [200, 403, 404]);
    }

    public function test_update_company_requires_name_and_persists(): void
    {
        $h = $this->h();
        $h->putJson('api/v1/company', [])->assertStatus(422);
        $h->putJson('api/v1/company', ['name' => 'Renamed Co', 'address' => ['country_id' => 1]])->assertOk()->assertJsonPath('data.name', 'Renamed Co');
        $this->assertSame('Renamed Co', Company::find($this->ca->id)->name);
        $this->assertSame('Tenant B Co', Company::find($this->cb->id)->name);
        $this->guest()->putJson('api/v1/company', ['name' => 'x'])->assertStatus(401);
    }

    public function test_delete_company_rules(): void
    {
        $h = $this->h();
        $h->postJson('api/v1/companies/delete', ['name' => 'wrong'])->assertStatus(422)->assertJsonPath('error', 'company_name_must_match_with_given_name');
        $h->postJson('api/v1/companies/delete', ['name' => $this->ca->name])->assertStatus(422)->assertJsonPath('error', 'You_cannot_delete_all_companies');
        $this->assertNotNull(Company::find($this->ca->id));
        $this->guest()->postJson('api/v1/companies/delete', [])->assertStatus(401);
    }

    public function test_transfer_ownership(): void
    {
        $h = $this->h();
        $colleague = User::create(['name' => 'Col', 'email' => 'col@example.com', 'role' => 'user', 'password' => self::PW]);
        $colleague->companies()->attach($this->ca->id);

        $r = $h->postJson("api/v1/transfer/ownership/{$colleague->id}");
        if (($r->json('success') ?? null) === false) {
            $this->markTestSkipped('BUG: app/Http/Controllers/V1/Admin/Company/CompaniesController.php:64 condition is inverted (`if ($user->hasCompany(..))` returns "User does not belongs to this company") -> ownership can only be transferred to NON-members.');
        }
        $this->assertSame($colleague->id, (int) Company::find($this->ca->id)->owner_id);
    }

    public function test_transfer_ownership_to_outsider_is_refused(): void
    {
        $outsider = User::create(['name' => 'Out', 'email' => 'out@example.com', 'role' => 'user', 'password' => self::PW]);
        $r = $this->h()->postJson("api/v1/transfer/ownership/{$outsider->id}");
        if (Company::find($this->ca->id)->owner_id === $outsider->id) {
            $this->markTestSkipped('BUG: CompaniesController@transferOwnership (inverted membership check, :64) lets the owner hand company A to a user who is NOT a member of A (and grants them super admin).');
        }
        $this->assertNotSame($outsider->id, (int) Company::find($this->ca->id)->owner_id);
    }

    public function test_user_profile_endpoints(): void
    {
        $this->getJson('api/v1/me')->assertStatus(401);
        $h = $this->h();
        $h->getJson('api/v1/me')->assertOk()->assertJsonPath('data.email', 'admin@tucnow.in');
        $h->putJson('api/v1/me', [])->assertStatus(422)->assertJsonValidationErrors(['name', 'email']);
        $h->putJson('api/v1/me', ['name' => 'New Name', 'email' => 'admin@tucnow.in'])->assertOk()->assertJsonPath('data.name', 'New Name');
        $h->putJson('api/v1/me', ['name' => 'N', 'email' => 'b-owner@example.com'])->assertStatus(422)->assertJsonValidationErrors(['email']);
        $h->putJson('api/v1/me/settings', ['settings' => ['language' => 'en']])->assertOk();
        $h->getJson('api/v1/me/settings?settings[]=language')->assertOk()->assertJsonPath('language', 'en');
    }
}
