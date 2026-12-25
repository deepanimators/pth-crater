<?php

namespace Tests\Feature\PublicApi;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\MiniYaml;
use Tests\Support\PublicApiTestCase;

/**
 * Contract test for docs/api/openapi.yaml:
 *  1. every documented path+method is a registered route (and its x-required-scope matches the route's scope middleware)
 *  2. every registered /api/public/v1 route is documented
 *  3. real responses (success and error) validate against the documented schemas, incl. no undocumented fields
 *     where a schema says additionalProperties: false
 */
class OpenApiContractTest extends PublicApiTestCase
{
    protected $spec;

    protected function setUp(): void
    {
        parent::setUp();
        $this->spec = MiniYaml::parse(file_get_contents(base_path('docs/api/openapi.yaml')));
    }

    protected function operations(): array
    {
        $ops = [];
        foreach ($this->spec['paths'] as $path => $methods) {
            foreach ($methods as $method => $op) {
                $ops[] = [strtoupper($method), $path, $op];
            }
        }

        return $ops;
    }

    public function test_spec_is_a_valid_openapi_3_document()
    {
        $this->assertStringStartsWith('3.', $this->spec['openapi']);
        $this->assertNotEmpty($this->spec['info']['version']);
        $this->assertArrayHasKey('bearerAuth', $this->spec['components']['securitySchemes']);

        $ids = [];
        foreach ($this->operations() as [$method, $path, $op]) {
            $this->assertNotEmpty($op['operationId'], "$method $path has no operationId");
            $this->assertNotContains($op['operationId'], $ids, 'duplicate operationId');
            $ids[] = $op['operationId'];
            $this->assertNotEmpty($op['x-required-scope'], "$method $path has no x-required-scope");
            $this->assertArrayHasKey('401', $op['responses']);
            $this->assertRefsResolve($op);
        }
    }

    protected function assertRefsResolve($node)
    {
        if (is_array($node)) {
            foreach ($node as $k => $v) {
                if ($k === '$ref') {
                    $this->assertNotNull($this->resolveRef($v), "unresolvable $v");
                } else {
                    $this->assertRefsResolve($v);
                }
            }
        }
    }

    public function test_every_documented_operation_is_a_registered_route_with_the_same_scope()
    {
        $routes = [];
        foreach (Route::getRoutes() as $route) {
            if (strpos($route->uri(), 'api/public/v1/') === 0) {
                foreach ($route->methods() as $m) {
                    if ($m !== 'HEAD') {
                        $routes[$m.' /'.substr($route->uri(), strlen('api/public/v1/'))] = $route;
                    }
                }
            }
        }

        foreach ($this->operations() as [$method, $path, $op]) {
            $key = $method.' '.$path;
            $this->assertArrayHasKey($key, $routes, "documented but not routed: $key");

            $scopes = array_values(array_filter($routes[$key]->gatherMiddleware(), function ($m) {
                return is_string($m) && strpos($m, 'public-api.scope:') === 0;
            }));
            $this->assertSame(['public-api.scope:'.$op['x-required-scope']], $scopes, "scope mismatch for $key");
        }
    }

    public function test_every_registered_public_route_is_documented()
    {
        $documented = [];
        foreach ($this->operations() as [$method, $path]) {
            $documented[] = $method.' api/public/v1'.$path;
        }

        foreach (Route::getRoutes() as $route) {
            if (strpos($route->uri(), 'api/public/v1/') !== 0) {
                continue;
            }
            foreach ($route->methods() as $m) {
                if ($m !== 'HEAD') {
                    $this->assertContains($m.' '.$route->uri(), $documented, 'routed but undocumented: '.$m.' '.$route->uri());
                }
            }
        }
    }

    public function test_real_responses_match_the_documented_schemas()
    {
        $A = $this->companyA;
        $customer = $this->customerFor($A, 'Contract Customer');
        $invoiceId = $this->invoiceFor($A, $customer, 'INV-C-1');
        DB::table('invoice_items')->insert(['invoice_id' => $invoiceId, 'name' => 'Consulting', 'quantity' => 2, 'price' => 5000, 'total' => 10000,
            'discount_type' => 'fixed', 'discount' => 0, 'discount_val' => 0, 'tax' => 0, 'company_id' => $A->id, 'created_at' => now(), 'updated_at' => now()]);
        $estimateId = (int) DB::table('estimates')->insertGetId(['estimate_date' => '2026-12-01', 'expiry_date' => '2026-12-31', 'estimate_number' => 'EST-C-1',
            'status' => 'DRAFT', 'tax_per_item' => 'NO', 'discount_per_item' => 'NO', 'discount' => 0, 'discount_type' => 'fixed', 'discount_val' => 0,
            'sub_total' => 100, 'total' => 100, 'tax' => 0, 'unique_hash' => 'est-c-1', 'company_id' => $A->id, 'customer_id' => $customer->id,
            'currency_id' => 1, 'exchange_rate' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('estimate_items')->insert(['estimate_id' => $estimateId, 'name' => 'Quote line', 'quantity' => 1, 'price' => 100, 'total' => 100,
            'discount_type' => 'fixed', 'discount' => 0, 'discount_val' => 0, 'tax' => 0, 'company_id' => $A->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('payments')->insert(['payment_number' => 'PAY-C-1', 'payment_date' => '2026-12-05', 'amount' => 5000, 'unique_hash' => 'pay-c-1',
            'invoice_id' => $invoiceId, 'company_id' => $A->id, 'customer_id' => $customer->id, 'currency_id' => 1, 'exchange_rate' => 1,
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('expense_categories')->insert(['name' => 'Travel', 'company_id' => $A->id, 'created_at' => now(), 'updated_at' => now()]);
        $catId = (int) DB::table('expense_categories')->value('id');

        [$token] = $this->makeKey($A, array_merge($this->allReadScopes(), ['customers:write', 'items:write', 'expenses:write']));
        $h = $this->bearer($token);

        // reads: list + show for every resource
        foreach (['customers', 'items', 'invoices', 'estimates', 'payments', 'expenses'] as $resource) {
            if ($resource === 'items') {
                $this->postJson('/api/public/v1/items', ['name' => 'Widget', 'price' => 1000], $h)->assertStatus(201);
            }
            if ($resource === 'expenses') {
                $this->postJson('/api/public/v1/expenses', ['expense_date' => '2026-12-02', 'expense_category_id' => $catId, 'amount' => 900, 'currency_id' => 1], $h)->assertStatus(201);
            }

            $list = $this->getJson('/api/public/v1/'.$resource, $h);
            $this->assertMatchesSpec('GET', '/'.$resource, $list);
            $this->assertNotEmpty($list->json('data'), "$resource list is empty - the contract test needs a row");

            $this->assertMatchesSpec('GET', '/'.$resource.'/{id}', $this->getJson('/api/public/v1/'.$resource.'/'.$list->json('data.0.id'), $h));
        }

        // writes
        $c = $this->postJson('/api/public/v1/customers', ['name' => 'New Co', 'email' => 'new@example.test', 'currency_id' => 1], $h);
        $this->assertMatchesSpec('POST', '/customers', $c);
        $this->assertMatchesSpec('PUT', '/customers/{id}', $this->putJson('/api/public/v1/customers/'.$c->json('data.id'), ['name' => 'New Co 2', 'email' => 'new@example.test', 'currency_id' => 1], $h));
        $i = $this->postJson('/api/public/v1/items', ['name' => 'Gadget', 'price' => 7000], $h);
        $this->assertMatchesSpec('POST', '/items', $i);
        $this->assertMatchesSpec('PUT', '/items/{id}', $this->putJson('/api/public/v1/items/'.$i->json('data.id'), ['name' => 'Gadget 2', 'price' => 7100], $h));
        $e = $this->postJson('/api/public/v1/expenses', ['expense_date' => '2026-12-03', 'expense_category_id' => $catId, 'amount' => 100, 'currency_id' => 1], $h);
        $this->assertMatchesSpec('POST', '/expenses', $e);
        $this->assertMatchesSpec('PUT', '/expenses/{id}', $this->putJson('/api/public/v1/expenses/'.$e->json('data.id'), ['expense_date' => '2026-12-03', 'expense_category_id' => $catId, 'amount' => 150, 'currency_id' => 1], $h));

        // documented error responses
        $this->assertMatchesSpec('GET', '/customers', $this->getJson('/api/public/v1/customers'));                            // 401
        $this->assertMatchesSpec('GET', '/customers/{id}', $this->getJson('/api/public/v1/customers/999999', $h));            // 404
        $this->assertMatchesSpec('GET', '/customers', $this->getJson('/api/public/v1/customers?limit=500', $h));              // 422
        $this->assertMatchesSpec('POST', '/customers', $this->postJson('/api/public/v1/customers', [], $h));                  // 422
        [$ro] = $this->makeKey($A, ['customers:read']);
        $this->assertMatchesSpec('POST', '/customers', $this->postJson('/api/public/v1/customers', ['name' => 'x'], $this->bearer($ro))); // 403
    }

    // -- mini JSON-schema validator for the subset the spec uses ----------------------------------------------

    protected function assertMatchesSpec(string $method, string $path, $response)
    {
        $op = $this->spec['paths'][$path][strtolower($method)] ?? null;
        $this->assertNotNull($op, "$method $path is not in the spec");

        $status = (string) $response->getStatusCode();
        $this->assertArrayHasKey($status, $op['responses'], "$method $path answered $status which the spec does not document: ".$response->getContent());

        $def = $op['responses'][$status];
        if (isset($def['$ref'])) {
            $def = $this->resolveRef($def['$ref']);
        }

        $schema = $def['content']['application/json']['schema'] ?? null;
        $this->assertNotNull($schema, "$method $path $status has no JSON schema");

        $errors = $this->validate(json_decode($response->getContent(), true), $schema, '$');
        $this->assertSame([], $errors, "$method $path $status does not match the spec:\n".implode("\n", $errors)."\nbody: ".$response->getContent());
    }

    protected function resolveRef(string $ref)
    {
        $node = $this->spec;
        foreach (explode('/', ltrim($ref, '#/')) as $part) {
            if (! is_array($node) || ! array_key_exists($part, $node)) {
                return null;
            }
            $node = $node[$part];
        }

        return $node;
    }

    protected function validate($value, array $schema, string $at): array
    {
        if (isset($schema['$ref'])) {
            return $this->validate($value, $this->resolveRef($schema['$ref']), $at);
        }

        if ($value === null) {
            return ! empty($schema['nullable']) ? [] : ["$at is null but not nullable"];
        }

        $errors = [];
        $type = $schema['type'] ?? null;

        $ok = [
            null => true,
            'string' => is_string($value), 'integer' => is_int($value), 'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value), 'array' => is_array($value) && array_keys($value) === range(0, count($value) - 1) || $value === [],
            'object' => is_array($value) && ($value === [] || array_keys($value) !== range(0, count($value) - 1)),
        ][$type] ?? false;

        if (! $ok) {
            return ["$at should be $type, got ".gettype($value)];
        }

        if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            $errors[] = "$at not in enum (".json_encode($value).')';
        }

        if ($type === 'object') {
            foreach ($schema['required'] ?? [] as $req) {
                if (! array_key_exists($req, $value)) {
                    $errors[] = "$at missing required '$req'";
                }
            }
            $props = $schema['properties'] ?? [];
            foreach ($value as $k => $v) {
                if (isset($props[$k])) {
                    $errors = array_merge($errors, $this->validate($v, $props[$k], "$at.$k"));
                } elseif (isset($schema['additionalProperties']) && $schema['additionalProperties'] === false) {
                    $errors[] = "$at has undocumented property '$k'";
                }
            }
        }

        if ($type === 'array' && isset($schema['items'])) {
            foreach ($value as $n => $item) {
                $errors = array_merge($errors, $this->validate($item, $schema['items'], "{$at}[$n]"));
            }
        }

        return $errors;
    }
}
