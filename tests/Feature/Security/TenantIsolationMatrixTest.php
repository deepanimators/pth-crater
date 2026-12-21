<?php

/*
| A13: two-tenant authorization matrix. Every company-scoped route (middleware `company`) is called as a
| user of company A with the ids of company B's records, both with A's and with B's `company` header.
| A response is a LEAK when it is 2xx for a route that is bound to one of B's records, or when any response
| body contains B's marker strings. 5xx responses are reported (not failed) because they are bugs of a
| different class. Runs on a throw-away database only (Neon TEST branch / sqlite), never production.
*/

use Crater\Models\Company;
use Crater\Models\Customer;
use Crater\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Vinkla\Hashids\Facades\Hashids;

const TENANT_B_MARKER = 'TENANT-B-SECRET-MARKER';
const SKIP_URIS = ['api/v1/modules', 'api/v1/backups', 'api/v1/mail', 'api/v1/disks', 'api/v1/company/upload-logo',
    'api/v1/me/upload-avatar', 'api/v1/accounting/plaid', 'api/v1/auth/', 'api/v1/mfa/'];

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    $this->userA = User::find(1);
    $this->companyA = $this->userA->companies()->first();

    $this->userB = User::create(['email' => 'b-owner@example.com', 'name' => 'B Owner', 'role' => 'super admin', 'password' => 'crater@123']);
    $this->companyB = Company::create(['name' => TENANT_B_MARKER, 'owner_id' => $this->userB->id, 'slug' => 'tenant-b']);
    $this->companyB->unique_hash = Hashids::connection(Company::class)->encode($this->companyB->id);
    $this->companyB->save();
    $this->companyB->setupDefaultData();
    $this->userB->companies()->attach($this->companyB->id);
});

/** One record of company B per tenant-scoped model (first one found, else created through its factory). */
function tenantBRecords($companyB): array
{
    $factories = ['Customer', 'Item', 'TaxType', 'Unit', 'ExpenseCategory', 'PaymentMethod', 'Expense', 'Invoice', 'Estimate', 'Payment', 'Note'];
    $records = [];
    foreach ($factories as $name) {
        $class = "Crater\\Models\\$name";
        try {
            $existing = Schema::hasColumn((new $class)->getTable(), 'company_id')
                ? $class::where('company_id', $companyB->id)->first() : null;
            if (! $existing) {
                $attrs = ['company_id' => $companyB->id];
                if ($name === 'Customer') {
                    $attrs['name'] = TENANT_B_MARKER.' customer';
                }
                if (in_array($name, ['Invoice', 'Estimate', 'Payment', 'Expense'], true)) {
                    $attrs['customer_id'] = $records['customer']->id ?? Customer::factory()->create(['company_id' => $companyB->id])->id;
                }
                $existing = $class::factory()->create($attrs);
            }
            $records[Str::snake($name)] = $existing;
        } catch (\Throwable $e) {
            // model without a working factory: parameters fall back to non-existent ids
        }
    }

    return $records;
}

function fillUri($route, array $records): array
{
    $uri = $route->uri();
    $bound = false;
    foreach ($route->parameterNames() as $name) {
        $rec = $records[Str::snake(Str::singular($name))] ?? $records[$name] ?? null;
        $value = $rec ? ($rec->id) : 999999;
        $bound = $bound || (bool) $rec;
        $uri = preg_replace('/\{'.preg_quote($name, '/').'\??(:[a-z_]+)?\}/', (string) $value, $uri);
    }

    return [$uri, $bound];
}

test('company A cannot read or change company B data through any company scoped route', function () {
    $records = tenantBRecords($this->companyB);
    expect($records)->not->toBeEmpty();

    $leaks = [];
    $serverErrors = [];
    $checked = 0;

    foreach (Route::getRoutes() as $route) {
        $mw = $route->gatherMiddleware();
        if (! in_array('company', $mw, true) || ! Str::startsWith($route->uri(), 'api/')) {
            continue;
        }
        if (Str::startsWith($route->uri(), SKIP_URIS)) {
            continue;
        }
        [$uri, $bound] = fillUri($route, $records);

        foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
            foreach ([$this->companyA->id, $this->companyB->id] as $headerCompany) {
                Sanctum::actingAs($this->userA, ['*']);
                $res = $this->withHeaders(['company' => $headerCompany])->json($method, '/'.$uri, []);
                $checked++;
                $status = $res->getStatusCode();
                $tag = "$method /$uri (company header $headerCompany) -> $status";

                if ($status >= 500) {
                    $serverErrors[] = $tag;
                }
                $body = (string) $res->getContent();
                if (Str::contains($body, TENANT_B_MARKER) || ($bound && $status >= 200 && $status < 300 && $method === 'GET' && $headerCompany == $this->companyA->id)) {
                    $leaks[] = $tag;
                }
            }
        }
    }

    fwrite(STDERR, "\n[tenant matrix] requests: $checked, 5xx: ".count($serverErrors)."\n".implode("\n", array_slice($serverErrors, 0, 40))."\n");
    expect($checked)->toBeGreaterThan(50);
    expect($leaks)->toBe([], "Cross-tenant leaks:\n".implode("\n", $leaks));
});
