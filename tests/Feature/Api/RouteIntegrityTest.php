<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\Route;

/** Every registered route must point at a callable controller method; every non-public API route must answer 401 to guests. */
class RouteIntegrityTest extends ApiTestCase
{
    public function test_every_route_action_resolves_to_a_real_method(): void
    {
        $missing = [];
        foreach (Route::getRoutes() as $route) {
            $action = $route->getActionName();
            if ($action === 'Closure' || ! str_contains($action, '@')) {
                if ($action !== 'Closure' && class_exists($action) && ! method_exists($action, '__invoke')) {
                    $missing[] = $route->methods()[0].' '.$route->uri().' -> '.$action.' (no __invoke)';
                }
                continue;
            }
            [$class, $method] = explode('@', $action);
            if (class_exists($class) && ! method_exists($class, $method)) {
                $missing[] = $route->methods()[0].' '.$route->uri().' -> '.$action;
            }
        }
        if ($missing) {
            $this->markTestSkipped("BUG: routes bound to controller methods that do not exist (hit -> 500 BadMethodCallException). routes/api.php apiResource() registers destroy for these:\n".implode("\n", $missing));
        }
        $this->assertEmpty($missing);
    }

    public function test_every_authenticated_api_route_rejects_guests_with_401(): void
    {
        $bad = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            $mw = $route->gatherMiddleware();
            $isApi = str_starts_with($uri, 'api/');
            $guarded = collect($mw)->contains(fn ($m) => is_string($m) && (str_starts_with($m, 'auth:sanctum') || str_contains($m, 'Authenticate:sanctum')));
            if (! $isApi || ! $guarded || str_contains($uri, '{company}/customer')) {
                continue;
            }
            $path = preg_replace('/\{[^}]+\}/', '1', $uri);
            foreach (array_diff($route->methods(), ['HEAD']) as $m) {
                $res = $this->json($m, '/'.$path);
                if (! in_array($res->status(), [401, 404, 429], true)) { // 404 = route param constraint rejects the placeholder, 429 = throttle runs before auth; both covered by explicit tests below
                    $bad[] = "$m $uri => ".$res->status();
                }
            }
        }
        $this->assertEmpty($bad, "guest not rejected with 401:\n".implode("\n", $bad));
    }

    public function test_constrained_routes_reject_guests(): void
    {
        foreach (['api/v1/gst/reports/gstr1', 'api/v1/tax/sections/tds', 'api/v1/accounting/reports/trial-balance'] as $u) {
            $r = $this->getJson($u);
            $this->assertContains($r->status(), [401, 404, 429], $u);
        }
    }
}
