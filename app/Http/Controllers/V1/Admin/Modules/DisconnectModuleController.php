<?php

namespace Crater\Http\Controllers\V1\Admin\Modules;

use Crater\Http\Controllers\Controller;
use Crater\Support\Modules\EntitlementService;
use Illuminate\Http\Request;

/** POST /api/v1/modules/disconnect — forget the token and the licence; grandfathered companies keep access. */
class DisconnectModuleController extends Controller
{
    public function __invoke(Request $request, EntitlementService $entitlements)
    {
        $this->authorize('manage modules');
        $this->authorize('platform admin');

        $entitlements->disconnect();

        return response()->json(['success' => true] + $entitlements->summary());
    }
}
