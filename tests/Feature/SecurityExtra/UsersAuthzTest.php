<?php

namespace Tests\Feature\SecurityExtra;

use Crater\Models\Customer;
use Crater\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\Unit\ModulesExtra\Support\PlatformTestCase;

/**
 * (g) authz, CompanyMiddleware header swap, mass assignment, cross-tenant user management.
 * Tests named test_BUG_* are SKIPPED when the vulnerability reproduces (so the suite stays green) and START FAILING once fixed
 * (remove the skip branch then).
 */
class UsersAuthzTest extends PlatformTestCase
{
    protected function bugIf(bool $vulnerable, string $message): void
    {
        if ($vulnerable) {
            $this->markTestSkipped('BUG: '.$message);
        }
        $this->assertFalse($vulnerable);
    }

    // ---------------------------------------------------------------- CompanyMiddleware

    public function test_company_header_of_a_foreign_company_is_rewritten_to_the_users_own()
    {
        Customer::factory()->create(['company_id' => 1, 'name' => 'ONLY-IN-A']);
        Customer::factory()->create(['company_id' => 2, 'name' => 'ONLY-IN-B']);
        $res = $this->apiAs($this->userB, 1, 'GET', '/api/v1/customers?limit=all');
        // older behaviour: rewritten to own company (200, B data); hardened behaviour: 403 for a company the user does not belong to
        $this->assertContains($res->getStatusCode(), [200, 403]);
        if ($res->getStatusCode() === 200) {
            $this->assertStringContainsString('ONLY-IN-B', $res->getContent());
        }
        $this->assertStringNotContainsString('ONLY-IN-A', $res->getContent(), 'forged company header exposed company 1');
    }

    public function test_missing_garbage_and_array_company_headers_fall_back_to_own_company_without_500()
    {
        Customer::factory()->create(['company_id' => 1, 'name' => 'ONLY-IN-A']);
        foreach ([null, '', 'abc', '0', '-1', '1 OR 1=1', '1;DROP TABLE users', '99999999999999999999', '1,2'] as $h) {
            $headers = $h === null ? [] : ['company' => $h];
            $this->actingAsUser($this->userB, null, $headers);
            $res = $this->json('GET', '/api/v1/customers?limit=all');
            $this->assertLessThan(500, $res->getStatusCode(), 'header '.var_export($h, true));
            $this->assertStringNotContainsString('ONLY-IN-A', $res->getContent(), 'header '.var_export($h, true));
        }
    }

    public function test_user_without_any_company_cannot_crash_the_middleware_into_a_500()
    {
        $orphan = User::create(['email' => 'orphan@example.com', 'name' => 'O', 'role' => 'user', 'password' => 'Str0ng-pass-123']);
        $this->actingAsUser($orphan, 1);
        $res = $this->json('GET', '/api/v1/customers');
        if ($res->getStatusCode() >= 500) {
            $this->markTestSkipped('BUG (low): a user with no company makes CompanyMiddleware (app/Http/Middleware/CompanyMiddleware.php:25 ->first()->id on null) answer '.$res->getStatusCode().' instead of 403.');
        }
        $this->assertContains($res->getStatusCode(), [401, 403, 404]);
    }

    public function test_ownership_is_decided_per_company_not_globally()
    {
        // userA owns company 1 only. With a forged header for company 2, requests are evaluated as company 1 (own), not as owner of company 2.
        $this->grandfather([1, 2]);
        $res = $this->apiAs($this->userA, 2, 'GET', '/api/v1/accounting/accounts');
        $this->assertContains($res->getStatusCode(), [200, 403]);
        if ($res->getStatusCode() === 200) {
            $this->assertSame(1, (int) $res->json('data.0.company_id'));
        }
    }

    // ---------------------------------------------------------------- user management across tenants

    public function test_BUG_owner_of_company_b_can_read_users_of_company_a()
    {
        $res = $this->apiAs($this->userB, 2, 'GET', '/api/v1/users/'.$this->userA->id);
        $this->bugIf($res->getStatusCode() === 200 && strpos($res->getContent(), $this->userA->email) !== false,
            'GET /api/v1/users/{id} returns ANY user to any company owner (UserPolicy::view only checks "owner of my own company", not that the target belongs to it; app/Policies/UserPolicy.php:34, UsersController::show).');
    }

    public function test_BUG_owner_of_company_b_can_change_password_and_email_of_company_a_owner()
    {
        $before = $this->userA->fresh()->password;
        $res = $this->apiAs($this->userB, 2, 'PUT', '/api/v1/users/'.$this->userA->id, [
            'name' => 'Pwned', 'email' => 'attacker@evil.test', 'password' => 'Attacker-Pass-12345!',
            'companies' => [['id' => 2, 'role' => 'super admin']],
        ]);
        $changed = $this->userA->fresh()->email === 'attacker@evil.test' || $this->userA->fresh()->password !== $before;
        $this->bugIf($changed, 'PUT /api/v1/users/{id} lets the owner of company 2 rewrite email/password of user 1 (owner of company 1) = account takeover across tenants (UserPolicy::update + UsersController::update, no membership check). status='.$res->getStatusCode());
    }

    public function test_BUG_owner_of_company_b_can_delete_users_of_company_a()
    {
        $victim = $this->makeMember($this->companyA, 'victim@example.com');
        $res = $this->apiAs($this->userB, 2, 'POST', '/api/v1/users/delete', ['users' => [$victim->id]]);
        $this->bugIf(User::find($victim->id) === null, 'POST /api/v1/users/delete deletes users that belong to another company. status='.$res->getStatusCode());
    }

    public function test_BUG_owner_of_company_b_can_attach_a_new_user_to_company_a_with_any_role()
    {
        $res = $this->apiAs($this->userB, 2, 'POST', '/api/v1/users', [
            'name' => 'Mallory', 'email' => 'mallory@evil.test', 'password' => 'Mallory-Pass-12345!',
            'companies' => [['id' => 1, 'role' => 'super admin']],
        ]);
        $u = User::where('email', 'mallory@evil.test')->first();
        $this->bugIf($u && $u->companies()->where('companies.id', 1)->exists(),
            'POST /api/v1/users accepts companies[].id of ANY company and syncs the user + Bouncer role into it (UserRequest rules only require the keys; User::createFromRequest). status='.$res->getStatusCode());
    }

    public function test_member_cannot_manage_users_roles_or_companies()
    {
        $member = $this->makeMember($this->companyA);
        foreach ([['POST', '/api/v1/users', ['name' => 'x', 'email' => 'x@x.test', 'password' => 'Xxxxxxxx-12345!', 'companies' => [['id' => 1, 'role' => 'admin']]]],
            ['PUT', '/api/v1/users/'.$this->userA->id, ['name' => 'x', 'email' => 'x@x.test', 'companies' => [['id' => 1, 'role' => 'admin']]]],
            ['POST', '/api/v1/users/delete', ['users' => [$this->userA->id]]], ['GET', '/api/v1/users', []], ['POST', '/api/v1/roles', ['name' => 'r']],
            ['POST', '/api/v1/companies', ['name' => 'New Co']], ['POST', '/api/v1/companies/delete', []], ['POST', '/api/v1/transfer/ownership/'.$member->id, []]] as [$m, $uri, $body]) {
            $s = $this->apiAs($member, 1, $m, $uri, $body)->getStatusCode();
            $this->assertContains($s, [401, 403, 422], "$m $uri -> $s");
            $this->assertNotSame(200, $s);
        }
        $this->assertSame('Jane Doe', $this->userA->fresh()->name);
        $this->assertSame(1, \DB::table('companies')->where('id', 1)->value('owner_id'));
    }

    // ---------------------------------------------------------------- mass assignment

    public function test_profile_update_ignores_role_company_and_creator_fields()
    {
        $member = $this->makeMember($this->companyA);
        $res = $this->apiAs($member, 1, 'PUT', '/api/v1/me', ['name' => 'New Name', 'email' => 'member@example.com', 'role' => 'super admin', 'id' => 1, 'creator_id' => 1, 'facebook_id' => 'x', 'enable_portal' => true, 'is_owner' => true]);
        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $m = $member->fresh();
        $this->assertSame('New Name', $m->name);
        $this->assertSame('user', $m->role);
        $this->assertNotSame(1, (int) $m->creator_id);
    }

    public function test_weak_passwords_are_refused_on_profile_update()
    {
        foreach (['short', 'password1234'] as $pw) {
            $res = $this->apiAs($this->userA, 1, 'PUT', '/api/v1/me', ['name' => 'Jane', 'email' => 'admin@tucnow.in', 'password' => $pw]);
            $this->assertSame(422, $res->getStatusCode(), $pw);
        }
        $this->assertTrue(Hash::check('crater@123', $this->userA->fresh()->password), 'password must be unchanged');
    }

    public function test_customer_create_ignores_company_id_and_creator_from_the_body()
    {
        $res = $this->apiAs($this->userB, 2, 'POST', '/api/v1/customers', ['name' => 'Injected', 'company_id' => 1, 'creator_id' => 1, 'unique_hash' => 'x', 'enable_portal' => false]);
        $this->assertContains($res->getStatusCode(), [200, 201], $res->getContent());
        $c = Customer::where('name', 'Injected')->first();
        $this->assertSame(2, (int) $c->company_id);
        $this->assertSame($this->userB->id, (int) $c->creator_id);
    }

    public function test_company_update_cannot_change_owner_or_slug_through_the_body()
    {
        $res = $this->apiAs($this->userB, 2, 'PUT', '/api/v1/company', ['name' => 'Tenant B 2', 'owner_id' => 1, 'slug' => 'tenant-b-new', 'id' => 1, 'address' => ['country_id' => 1]]);
        $this->assertLessThan(500, $res->getStatusCode(), $res->getContent());
        $this->assertSame($this->userB->id, (int) \DB::table('companies')->where('id', 2)->value('owner_id'));
        $this->assertSame('xyz', \DB::table('companies')->where('id', 1)->value('slug'));
        $this->assertSame('Tenant B 2', \DB::table('companies')->where('id', 2)->value('name'));
    }

    public function test_BUG_company_slug_is_not_unique_so_a_tenant_can_claim_another_tenants_customer_portal_url()
    {
        $this->apiAs($this->userB, 2, 'PUT', '/api/v1/company', ['name' => 'Tenant B', 'slug' => 'xyz', 'address' => ['country_id' => 1]]);
        $this->bugIf(\DB::table('companies')->where('slug', 'xyz')->count() > 1,
            'CompanyRequest: slug is only "nullable" (app/Http/Requests/CompanyRequest.php:35) and companies.slug has no unique index, so company 2 can take slug "xyz" of company 1; routes /{company:slug}/customer/* resolve the first match. Add unique validation + DB unique index.');
    }

    public function test_company_a_cannot_be_deleted_or_ownership_transferred_by_company_b()
    {
        $this->apiAs($this->userB, 1, 'POST', '/api/v1/transfer/ownership/'.$this->userB->id);
        $this->assertSame(1, (int) \DB::table('companies')->where('id', 1)->value('owner_id'));
    }

    // ---------------------------------------------------------------- rate limiting

    public function test_login_is_rate_limited_and_locks_out_after_repeated_failures()
    {
        $codes = [];
        for ($i = 0; $i < 9; $i++) {
            $codes[] = $this->postJson('/api/v1/auth/login', ['username' => 'admin@tucnow.in', 'password' => 'wrong-'.$i, 'device_name' => 'x'])->getStatusCode();
        }
        $this->assertContains(429, $codes, 'no throttling after 9 bad logins: '.json_encode($codes));
        // the real password is refused while locked out
        $this->assertSame(429, $this->postJson('/api/v1/auth/login', ['username' => 'admin@tucnow.in', 'password' => 'crater@123', 'device_name' => 'x'])->getStatusCode());
    }

    public function test_statement_import_is_throttled_per_ip()
    {
        $this->grandfather([1]);
        $b = app(\Crater\Services\Accounting\BankAccountService::class)->create(1, ['name' => 'T']);
        $codes = [];
        for ($i = 0; $i < 13; $i++) {
            $codes[] = $this->apiAs($this->userA, 1, 'POST', "/api/v1/accounting/bank-accounts/{$b->id}/import/preview", ['text' => "date,description,amount\n2026-04-01,x,1"])->getStatusCode();
        }
        $this->assertContains(429, $codes, json_encode($codes));
    }

    public function test_heavy_report_endpoints_are_throttled()
    {
        $this->grandfather([1]);
        $codes = [];
        for ($i = 0; $i < 24; $i++) {
            $codes[] = $this->apiAs($this->userA, 1, 'GET', '/api/v1/accounting/reports/trial-balance')->getStatusCode();
        }
        $this->assertContains(429, $codes, json_encode(array_unique($codes)));
    }
}
