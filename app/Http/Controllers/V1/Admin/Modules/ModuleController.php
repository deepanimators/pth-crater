<?php

namespace Crater\Http\Controllers\V1\Admin\Modules;

use Crater\Http\Controllers\Controller;
use Crater\Support\Modules\EntitlementService;
use Crater\Support\Modules\ModuleCatalogue;
use Crater\Support\Modules\ModuleGate;
use Illuminate\Http\Request;

class ModuleController extends Controller
{
    /** GET /api/v1/modules/{module} — one module (legacy shape: {data:{…}, meta:{modules:[…]}}). */
    public function __invoke(Request $request, string $module, ModuleCatalogue $catalogue, EntitlementService $entitlements)
    {
        $this->authorize('manage modules');

        $companyId = ModuleGate::currentCompanyId();
        $item = $catalogue->show(strtolower($module), $companyId);

        if (! $item) {
            return response()->json(['success' => false, 'error' => 'module_not_found'], 404);
        }

        // What the module adds (read from its bundled manifest) for the details screen.
        $manifest = $entitlements->registry()->get(strtolower($module));
        $item['manifest'] = $manifest ? [
            'abilities' => $manifest['abilities'],
            'menu' => $manifest['menu'],
            'optional' => $manifest['optional'],
            'requires_platform' => $manifest['requires_platform'],
            'scope' => $manifest['scope'],
            'feature_flags' => $manifest['feature_flags'],
        ] : null;

        $all = $catalogue->list($companyId);

        return response()->json(['data' => $item, 'meta' => ['modules' => $all['data'], 'connected' => $all['meta']['connected']]]);
    }
}
