<?php

namespace Crater\Http\Controllers\V1\Admin\Modules;

use Crater\Http\Controllers\Controller;
use Crater\Support\Modules\EntitlementService;
use Illuminate\Http\Request;

/** POST /api/v1/modules/connect {api_token} — connect this installation to the marketplace. */
class ConnectModuleController extends Controller
{
    public function __invoke(Request $request, EntitlementService $entitlements)
    {
        $this->authorize('manage modules');
        $this->authorize('platform admin');

        $request->validate(['api_token' => ['required', 'string', 'min:16', 'max:512']]);

        $result = $entitlements->connect($request->api_token);

        if (! $result['ok']) {
            return response()->json([
                'success' => false,
                'error' => $result['error'],
                'message' => $result['message'],
            ], in_array($result['error'], ['invalid_token', 'installation_revoked', 'domain_mismatch'], true) ? 422 : 502);
        }

        return response()->json(['success' => true, 'connected' => true] + $entitlements->summary());
    }
}
