<?php

namespace Crater\Http\Middleware;

use Closure;
use Crater\Support\Modules\EntitlementService;
use Crater\Support\Modules\ModuleGate;
use Illuminate\Http\Request;

/**
 * Route middleware `module:<slug>` — server-side gate of a licensed module.
 *
 *   402 module_not_licensed  (not entitled / suspended / expired+hidden / dependency missing / not installed)
 *   402 module_read_only     (licence expired and the module is read-only: GET/HEAD/OPTIONS still pass)
 *   403 module_disabled      (licensed, but the owner switched it off for this company)
 *
 * Data export routes (`…/export`) of modules with export_always are never blocked. During the grace
 * period everything works and X-Module-Grace-Until is added to the response.
 */
class EnsureModuleEnabled
{
    public function handle(Request $request, Closure $next, string $slug)
    {
        $companyId = ModuleGate::currentCompanyId();
        $state = ModuleGate::state($slug, $companyId);

        $isRead = in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true);
        $isExport = $state['export_always'] && ($request->is('*/export') || $request->is('*/export/*'));

        if ($state['installed'] && $isExport && $isRead) {
            return $next($request);
        }

        if (! $state['allowed']) {
            return $this->deny($state, $slug);
        }

        if (! $isRead && ! $state['writable']) {
            return $this->deny($state, $slug, 'module_read_only', 'The licence for the '.$state['name'].' module has expired; it is read-only until renewed.');
        }

        $response = $next($request);

        if ($state['status'] === 'grace' && $state['grace_until'] && method_exists($response, 'header')) {
            $response->header('X-Module-Grace-Until', $state['grace_until']);
        }

        return $response;
    }

    public function terminate($request, $response): void
    {
        // Soft-TTL licence refresh after the response has been sent (never blocks the user).
        try {
            app(EntitlementService::class)->refreshIfStale();
        } catch (\Throwable $e) {
        }
    }

    protected function deny(array $state, string $slug, ?string $error = null, ?string $message = null)
    {
        $name = $state['name'] ?? ucfirst($slug);

        if ($state['reason'] === 'not_enabled' && ! $error) {
            return response()->json([
                'success' => false,
                'error' => 'module_disabled',
                'module' => $slug,
                'reason' => 'not_enabled',
                'message' => "The {$name} module is switched off for this company. An owner can enable it under Settings → Modules.",
                'manage_url' => '/admin/modules/'.$slug,
            ], 403);
        }

        $reasons = [
            'not_installed' => "The {$name} module is not part of this installation.",
            'not_entitled' => "The {$name} module is not active for this company.",
            'suspended' => "The {$name} module has been suspended by the marketplace.",
            'expired' => "The licence for the {$name} module has expired.",
            'dependency_missing' => "The {$name} module needs other modules that are not active: ".implode(', ', $state['depends_on'] ?? []).'.',
        ];

        return response()->json([
            'success' => false,
            'error' => $error ?: 'module_not_licensed',
            'module' => $slug,
            'reason' => $state['reason'] ?? 'not_entitled',
            'message' => $message ?: ($reasons[$state['reason'] ?? 'not_entitled'] ?? $reasons['not_entitled']),
            'buy_url' => $state['buy_url'] ?? null,
            'manage_url' => '/admin/modules/'.$slug,
            'grace_until' => $state['grace_until'] ?? null,
        ], 402);
    }
}
