<?php

namespace Crater\Http\Controllers\V1\Admin\Modules;

use Crater\Http\Controllers\Controller;
use Crater\Support\Modules\EntitlementService;
use Illuminate\Http\Request;

/**
 * GET /internal/modules/refresh — licence refresh trigger for Vercel Cron. Guarded by CRON_SECRET
 * (Vercel sends `Authorization: Bearer $CRON_SECRET`); 404 when no secret is configured.
 */
class InternalRefreshController extends Controller
{
    public function __invoke(Request $request, EntitlementService $entitlements)
    {
        $secret = (string) config('marketplace.cron_secret');
        $given = (string) ($request->bearerToken() ?: $request->header('X-Cron-Secret'));

        abort_if($secret === '' || ! hash_equals($secret, $given), 404);

        $result = $entitlements->refresh(true);

        return response()->json(['ok' => $result['ok'], 'error' => $result['error'], 'changed' => $result['changed']]);
    }
}
