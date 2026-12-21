<?php

namespace Crater\Http\Controllers\V1\Admin\Modules;

use Crater\Http\Controllers\Controller;
use Crater\Support\Modules\ModuleCatalogue;
use Crater\Support\Modules\ModuleGate;
use Illuminate\Http\Request;

class ModuleController extends Controller
{
    /** GET /api/v1/modules/{module} — one module (legacy shape: {data:{…}, meta:{modules:[…]}}). */
    public function __invoke(Request $request, string $module, ModuleCatalogue $catalogue)
    {
        $this->authorize('manage modules');

        $companyId = ModuleGate::currentCompanyId();
        $item = $catalogue->show(strtolower($module), $companyId);

        if (! $item) {
            return response()->json(['success' => false, 'error' => 'module_not_found'], 404);
        }

        $all = $catalogue->list($companyId);

        return response()->json(['data' => $item, 'meta' => ['modules' => $all['data'], 'connected' => $all['meta']['connected']]]);
    }
}
