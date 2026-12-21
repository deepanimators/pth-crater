<?php

namespace Crater\Http\Controllers\V1\Admin\Modules;

use Crater\Http\Controllers\Controller;
use Crater\Models\CompanyModule;
use Crater\Models\LicenceEvent;
use Crater\Support\Modules\EntitlementService;
use Crater\Support\Modules\ModuleGate;
use Illuminate\Http\Request;

/** POST /api/v1/modules/{module}/enable — owner switches a licensed module on for the current company. */
class EnableModuleController extends Controller
{
    public function __invoke(Request $request, string $module, EntitlementService $entitlements)
    {
        $this->authorize('manage modules');

        $slug = strtolower($module);
        $companyId = ModuleGate::currentCompanyId();
        $registry = $entitlements->registry();

        if (! $registry->has($slug)) {
            return response()->json(['success' => false, 'error' => 'module_not_found'], 404);
        }

        $state = $entitlements->state($slug, $companyId);

        if (! $state['entitled']) {
            return response()->json([
                'success' => false,
                'error' => 'module_not_licensed',
                'module' => $slug,
                'reason' => $state['reason'],
                'message' => 'This module is not part of your licence yet.',
                'buy_url' => $state['buy_url'],
            ], 402);
        }

        $missing = [];
        foreach ($registry->get($slug)['depends_on'] as $dep) {
            if (! $entitlements->state($dep, $companyId)['allowed']) {
                $missing[] = $dep;
            }
        }

        if ($missing) {
            return response()->json([
                'success' => false,
                'error' => 'dependency_missing',
                'module' => $slug,
                'missing' => $missing,
                'message' => 'Enable these modules first: '.implode(', ', $missing).'.',
            ], 422);
        }

        $limit = $state['limits']['companies'] ?? null;
        $already = CompanyModule::where('company_id', $companyId)->where('slug', $slug)->where('enabled', true)->exists();

        if ($limit !== null && ! $already && $state['source'] !== 'grandfathered' && $entitlements->enabledCompanyCount($slug) >= (int) $limit) {
            return response()->json([
                'success' => false,
                'error' => 'company_limit_reached',
                'module' => $slug,
                'limit' => (int) $limit,
                'message' => 'Your plan covers '.(int) $limit.' company(ies) for this module.',
                'buy_url' => $state['buy_url'],
            ], 422);
        }

        CompanyModule::updateOrCreate(
            ['company_id' => $companyId, 'slug' => $slug],
            ['enabled' => true, 'enabled_by' => $request->user()->id, 'enabled_at' => now()]
        );

        $entitlements->forgetMemo();
        LicenceEvent::record('enabled', $slug, ['by' => $request->user()->id], $companyId);

        return response()->json(['success' => true, 'state' => $entitlements->state($slug, $companyId)]);
    }
}
