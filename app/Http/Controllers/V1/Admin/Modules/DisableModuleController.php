<?php

namespace Crater\Http\Controllers\V1\Admin\Modules;

use Crater\Http\Controllers\Controller;
use Crater\Models\CompanyModule;
use Crater\Models\LicenceEvent;
use Crater\Support\Modules\EntitlementService;
use Crater\Support\Modules\ModuleGate;
use Illuminate\Http\Request;

/** POST /api/v1/modules/{module}/disable — switch a module off for the current company (data is kept). */
class DisableModuleController extends Controller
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

        $blocking = [];
        foreach ($registry->dependentsOf($slug) as $dependent) {
            if ($entitlements->state($dependent, $companyId)['allowed']) {
                $blocking[] = $dependent;
            }
        }

        if ($blocking) {
            return response()->json([
                'success' => false,
                'error' => 'dependents_enabled',
                'module' => $slug,
                'blocking' => $blocking,
                'message' => 'Disable these modules first: '.implode(', ', $blocking).'.',
            ], 422);
        }

        CompanyModule::updateOrCreate(
            ['company_id' => $companyId, 'slug' => $slug],
            ['enabled' => false, 'enabled_by' => $request->user()->id, 'enabled_at' => now()]
        );

        $entitlements->forgetMemo();
        LicenceEvent::record('disabled', $slug, ['by' => $request->user()->id], $companyId);

        return response()->json(['success' => true, 'state' => $entitlements->state($slug, $companyId)]);
    }
}
