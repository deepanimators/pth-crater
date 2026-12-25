<?php

namespace Tests\Feature\Modules;

use Crater\Support\Modules\ModuleGate;
use Crater\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Unit\ModulesExtra\Support\PlatformTestCase;

/**
 * (a) every module route is gated by ->middleware('module:<slug>'), grandfathering, 402/403 answers.
 * sqlite :memory: via PgShimConnection.
 */
class ModuleGateRoutesTest extends PlatformTestCase
{
    protected function gatedSlug($route): ?array
    {
        $slugs = [];
        foreach ($route->gatherMiddleware() as $m) {
            if (is_string($m) && Str::startsWith($m, 'module:')) {
                $slugs[] = substr($m, 7);
            }
        }

        return $slugs ?: null;
    }

    public function test_every_accounting_banking_purchases_audit_route_is_module_gated()
    {
        $ungated = [];
        $seen = ['accounting' => 0, 'banking' => 0, 'purchases' => 0, 'audit-log' => 0];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            $expect = null;
            if (Str::startsWith($uri, 'api/v1/accounting/plaid/webhook')) {
                continue; // public by design, inert until configured
            }
            if (Str::startsWith($uri, 'api/v1/accounting/')) {
                $expect = 'accounting';
            }
            if (Str::startsWith($uri, 'api/v1/purchases')) {
                $expect = 'purchases';
            }
            if (Str::startsWith($uri, 'api/v1/audit-logs')) {
                $expect = 'audit-log';
            }
            if (! $expect) {
                continue;
            }
            $got = $this->gatedSlug($route) ?: [];
            $seen[$expect]++;
            if (! in_array($expect, $got, true)) {
                $ungated[] = $uri.' lacks module:'.$expect;
            }
            if (preg_match('#accounting/(bank-accounts|bank-transactions|rules|transaction-categories|plaid)#', $uri)) {
                $seen['banking']++;
                if (! in_array('banking', $got, true)) {
                    $ungated[] = $uri.' lacks module:banking';
                }
            }
            if (Str::contains($uri, 'ap-aging') && ! in_array('purchases', $got, true)) {
                $ungated[] = $uri.' lacks module:purchases';
            }
        }

        $this->assertSame([], $ungated);
        foreach ($seen as $slug => $n) {
            $this->assertGreaterThan(0, $n, "no routes found for $slug");
        }
    }

    public function test_every_gate_slug_used_in_routes_exists_in_a_manifest()
    {
        $registry = new ModuleRegistry();
        $unknown = [];
        foreach (Route::getRoutes() as $route) {
            foreach ($this->gatedSlug($route) ?: [] as $slug) {
                if (! $registry->has($slug)) {
                    $unknown[$slug] = $route->uri();
                }
            }
        }
        $this->assertSame([], $unknown);
    }

    public function test_gated_endpoints_answer_402_for_unlicensed_company_and_200_for_grandfathered()
    {
        $this->grandfather([1]);
        foreach (['/api/v1/accounting/accounts', '/api/v1/accounting/journal-entries', '/api/v1/purchases/vendors',
            '/api/v1/purchases/bills', '/api/v1/accounting/bank-accounts', '/api/v1/audit-logs', '/api/v1/accounting/reports/trial-balance'] as $uri) {
            $res = $this->apiAs($this->userB, $this->companyB->id, 'GET', $uri);
            $this->assertSame(402, $res->getStatusCode(), "$uri should be 402 for unlicensed company, got ".$res->getStatusCode());
            $res->assertJson(['error' => 'module_not_licensed']);

            $ok = $this->apiAs($this->userA, $this->companyA->id, 'GET', $uri);
            $this->assertNotContains($ok->getStatusCode(), [402, 403], "$uri must be reachable for grandfathered company 1");
        }
    }

    public function test_write_verbs_are_also_blocked_for_unlicensed_company()
    {
        $this->grandfather([1]);
        foreach ([['POST', '/api/v1/accounting/journal-entries'], ['POST', '/api/v1/purchases/vendors'], ['POST', '/api/v1/accounting/bank-accounts'],
            ['DELETE', '/api/v1/purchases/vendors/1'], ['POST', '/api/v1/accounting/accounts']] as [$m, $uri]) {
            $this->assertSame(402, $this->apiAs($this->userB, $this->companyB->id, $m, $uri, [])->getStatusCode(), "$m $uri");
        }
    }

    public function test_banking_needs_accounting_dependency_and_owner_switch()
    {
        $this->grandfather([1, 2]);
        $this->assertTrue(ModuleGate::allows('banking', 2));

        // owner switches banking off for company 2 -> 403 module_disabled, accounting unaffected
        \Crater\Models\CompanyModule::create(['company_id' => 2, 'slug' => 'banking', 'enabled' => false]);
        $this->resetModules();
        $res = $this->apiAs($this->userB, 2, 'GET', '/api/v1/accounting/bank-accounts');
        $this->assertSame(403, $res->getStatusCode());
        $res->assertJson(['error' => 'module_disabled']);
        $this->assertNotSame(402, $this->apiAs($this->userB, 2, 'GET', '/api/v1/accounting/accounts')->getStatusCode());
    }

    public function test_core_routes_are_never_gated()
    {
        $this->grandfather([1]);
        foreach (['/api/v1/customers', '/api/v1/invoices', '/api/v1/estimates', '/api/v1/expenses', '/api/v1/items'] as $uri) {
            $this->assertNotContains($this->apiAs($this->userB, $this->companyB->id, 'GET', $uri)->getStatusCode(), [402], $uri);
        }
    }

    public function test_company_id_for_gate_comes_from_company_middleware_not_a_forged_header()
    {
        // user A (grandfathered company 1) forges header of unlicensed company 2 => CompanyMiddleware rewrites to A's first company
        $this->grandfather([1]);
        // (older behaviour: header silently rewritten to the user's own company -> 200; hardened behaviour: 403 'no access to this company')
        $res = $this->apiAs($this->userA, 2, 'GET', '/api/v1/accounting/accounts');
        $this->assertContains($res->getStatusCode(), [200, 403]);
        if ($res->getStatusCode() === 200) {
            $this->assertSame(1, (int) $res->json('data.0.company_id'));
        }
        // and the reverse: B forging grandfathered company 1 must NOT get through
        $res = $this->apiAs($this->userB, 1, 'GET', '/api/v1/accounting/accounts');
        $this->assertContains($res->getStatusCode(), [402, 403], 'B must be evaluated as company 2 (402) or refused, never served as company 1');
        $this->assertStringNotContainsString('"company_id":1', $res->getContent());
    }
}
