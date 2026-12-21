<?php

namespace Crater\Http\Controllers\V1\Admin\Modules;

use Crater\Http\Controllers\Controller;
use Crater\Support\Modules\EntitlementService;
use Illuminate\Http\Request;

/**
 * GET /api/v1/modules/check?api_token=… — kept for the existing Vue screen. It validates the token with
 * the marketplace and, when valid, stores it ENCRYPTED and registers this installation. (The old UI then
 * also tries to save `api_token` through the global settings API; that key is refused server-side.)
 */
class ApiTokenController extends Controller
{
    public function __invoke(Request $request, EntitlementService $entitlements)
    {
        $this->authorize('manage modules');

        $result = $entitlements->connect((string) $request->query('api_token', $request->input('api_token', '')));

        if (! $result['ok']) {
            return response()->json(['success' => false, 'error' => $result['error'], 'message' => $result['message']]);
        }

        return response()->json(['success' => true, 'connected' => true, 'account' => $result['account']]);
    }
}
