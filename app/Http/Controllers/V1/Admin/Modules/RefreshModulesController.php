<?php

namespace Crater\Http\Controllers\V1\Admin\Modules;

use Crater\Http\Controllers\Controller;
use Crater\Support\Modules\EntitlementService;
use Crater\Support\Modules\ModuleGate;
use Illuminate\Http\Request;

/** POST /api/v1/modules/refresh — "Check licence now". */
class RefreshModulesController extends Controller
{
    public function __invoke(Request $request, EntitlementService $entitlements)
    {
        $this->authorize('manage modules');

        $result = $entitlements->refresh(true);

        return response()->json([
            'success' => $result['ok'],
            'error' => $result['error'],
            'changed' => $result['changed'],
            'licence' => $entitlements->summary(),
            'states' => array_values($entitlements->states(ModuleGate::currentCompanyId())),
        ], $result['ok'] || $result['error'] === 'not_connected' ? 200 : 502);
    }
}
