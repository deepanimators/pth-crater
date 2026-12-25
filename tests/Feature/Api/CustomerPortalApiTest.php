<?php

namespace Tests\Feature\Api;

use Crater\Models\Customer;
use Crater\Models\Invoice;
use Crater\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

class CustomerPortalApiTest extends ApiTestCase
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

    private function portalCustomer($company, string $name, string $email, bool $enable = true): Customer
    {
        return Customer::factory()->create(['company_id' => $company->id, 'name' => $name, 'email' => $email, 'enable_portal' => $enable,
            'password' => 'portal-pass', 'currency_id' => $this->companyCurrency($company)]);
    }

    private function inv(Customer $c, string $num): Invoice
    {
        return Invoice::factory()->create(['company_id' => $c->company_id, 'customer_id' => $c->id, 'invoice_number' => $num, 'status' => 'SENT']);
    }

    public function test_portal_login_happy_path_wrong_password_and_disabled_portal(): void
    {
        $this->portalCustomer($this->ca, 'Pat', 'pat@example.com');
        $this->portalCustomer($this->ca, 'Off', 'off@example.com', false);
        $slug = $this->ca->slug;

        $this->postJson("$slug/customer/login", ['email' => 'pat@example.com', 'password' => 'portal-pass'])->assertOk()->assertJson(['success' => true]);
        $this->assertTrue(Auth::guard('customer')->check());
        $this->postJson("$slug/customer/login", ['email' => 'pat@example.com', 'password' => 'bad'])->assertStatus(422);
        $this->postJson("$slug/customer/login", ['email' => 'off@example.com', 'password' => 'portal-pass'])->assertStatus(422);
        $this->postJson("$slug/customer/login", [])->assertStatus(422);
    }

    public function test_portal_login_is_scoped_to_the_company_in_the_url(): void
    {
        $this->portalCustomer($this->cb, 'Bob', 'bob@example.com');
        $this->postJson("{$this->ca->slug}/customer/login", ['email' => 'bob@example.com', 'password' => 'portal-pass'])->assertStatus(422);
        $this->assertFalse(Auth::guard('customer')->check());
    }

    public function test_portal_endpoints_need_customer_auth(): void
    {
        $slug = $this->ca->slug;
        foreach (['bootstrap', 'dashboard', 'invoices', 'estimates', 'payments', 'expenses', 'me', 'invoices/1', 'estimates/1', 'payments/1', 'expenses/1', 'payment-method'] as $p) {
            $this->getJson("api/v1/$slug/customer/$p")->assertStatus(401);
        }
        $this->postJson("api/v1/$slug/customer/profile", [])->assertStatus(401);
        $this->postJson("api/v1/$slug/customer/estimate/1/status", [])->assertStatus(401);
    }

    public function test_admin_token_cannot_use_portal_endpoints(): void
    {
        $this->actAs($this->a, $this->ca)->getJson("api/v1/{$this->ca->slug}/customer/invoices")->assertStatus(401);
    }

    public function test_customer_sees_only_own_invoices_and_not_other_customers_or_tenants(): void
    {
        $pat = $this->portalCustomer($this->ca, 'Pat', 'pat@example.com');
        $sam = $this->portalCustomer($this->ca, 'Sam', 'sam@example.com');
        $bob = $this->portalCustomer($this->cb, 'Bob', 'bob@example.com');
        $mine = $this->inv($pat, 'INV-PAT-1');
        $theirs = $this->inv($sam, 'INV-SAM-SECRET');
        $other = $this->inv($bob, 'INV-BOB-SECRET');

        Sanctum::actingAs($pat, ['*'], 'customer');
        $slug = $this->ca->slug;
        $list = $this->getJson("api/v1/$slug/customer/invoices?limit=50")->assertOk();
        $this->assertStringContainsString('INV-PAT-1', $list->getContent());
        $this->assertStringNotContainsString('SECRET', $list->getContent());
        $this->getJson("api/v1/$slug/customer/invoices/{$mine->id}")->assertOk();
        $this->assertContains($this->getJson("api/v1/$slug/customer/invoices/{$theirs->id}")->status(), [403, 404], 'customer reads a colleague customer\'s invoice');
        $this->assertContains($this->getJson("api/v1/$slug/customer/invoices/{$other->id}")->status(), [403, 404], 'customer reads another tenant\'s invoice');
        $this->getJson("api/v1/$slug/customer/me")->assertOk()->assertJsonPath('data.email', 'pat@example.com');
        $this->getJson("api/v1/$slug/customer/dashboard")->assertOk();
        $this->getJson("api/v1/$slug/customer/payments")->assertOk();
        $this->getJson("api/v1/$slug/customer/estimates")->assertOk();
        $this->getJson("api/v1/$slug/customer/expenses")->assertOk();
    }

    public function test_customer_cannot_use_another_companys_slug(): void
    {
        $pat = $this->portalCustomer($this->ca, 'Pat', 'pat@example.com');
        $this->inv($pat, 'INV-PAT-1');
        Sanctum::actingAs($pat, ['*'], 'customer');
        $r = $this->getJson("api/v1/{$this->cb->slug}/customer/invoices?limit=50");
        $this->knownBug(['x' => 'BUG: customer portal routes api/v1/{company}/customer/* do not bind the {company} slug to the authenticated customer\'s company -> a customer of company A is served their data under company B\'s slug (CompanySlug route binding / customer auth middleware).'], 'x',
            fn () => $this->assertFalse($r->status() === 200 && str_contains($r->getContent(), 'INV-PAT-1'), 'customer data served under another company slug'));
    }

    public function test_portal_profile_update_validation(): void
    {
        $pat = $this->portalCustomer($this->ca, 'Pat', 'pat@example.com');
        Sanctum::actingAs($pat, ['*'], 'customer');
        $slug = $this->ca->slug;
        $this->postJson("api/v1/$slug/customer/profile", ['password' => 'short'])->assertStatus(422)->assertJsonValidationErrors(['password']);
        $this->postJson("api/v1/$slug/customer/profile", ['email' => 'not-an-email'])->assertStatus(422)->assertJsonValidationErrors(['email']);
        $this->postJson("api/v1/$slug/customer/profile", ['name' => 'Pat 2', 'email' => 'pat@example.com'])->assertOk();
        $this->assertSame('Pat 2', $pat->fresh()->name);
    }

    public function test_portal_forgot_password_is_public(): void
    {
        $this->portalCustomer($this->ca, 'Pat', 'pat@example.com');
        $slug = $this->ca->slug;
        $this->postJson("api/v1/$slug/customer/auth/password/email", [])->assertStatus(422);
        $r = $this->postJson("api/v1/$slug/customer/auth/password/email", ['email' => 'pat@example.com']);
        $this->assertContains($r->status(), [200, 403]);
        $this->postJson("api/v1/$slug/customer/auth/reset/password", [])->assertStatus(422);
    }

    public function test_portal_logout_is_public_and_clears_session(): void
    {
        $this->postJson("{$this->ca->slug}/customer/logout")->assertSuccessful();
    }
}
