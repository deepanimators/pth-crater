<?php

namespace Crater\Support\Updates;

use Illuminate\Http\JsonResponse;

/**
 * In-place updates (download -> unzip -> copy files -> migrate) write into the code tree and run
 * migrations from the downloaded archive. That cannot work on Vercel's read-only filesystem and is a
 * remote-code-execution risk, so it is only possible on a developer machine
 * (UPDATES_ALLOW_IN_PLACE=true AND APP_ENV=local). Production updates are *deployments* announced by
 * the TUC Now marketplace.
 */
class UpdatesGuard
{
    public static function inPlaceAllowed(): bool
    {
        return filter_var(env('UPDATES_ALLOW_IN_PLACE', false), FILTER_VALIDATE_BOOLEAN)
            && app()->environment('local');
    }

    public static function denied(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => 'updates_are_deployed',
            'message' => 'Updates are rolled out by TUC Now through the marketplace (tucnow.in) and applied on the next deployment. In-place updating is disabled.',
        ], 410);
    }
}
