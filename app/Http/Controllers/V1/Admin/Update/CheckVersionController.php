<?php

namespace Crater\Http\Controllers\V1\Admin\Update;

use Crater\Http\Controllers\Controller;
use Crater\Support\Updates\ReleaseService;
use Illuminate\Http\Request;

class CheckVersionController extends Controller
{
    /**
     * Latest TUC Book release from the TUC Now marketplace (tucnow.in). Never fails with a 500:
     * an unreachable or unconfigured marketplace simply means "no update information".
     */
    public function __invoke(Request $request)
    {
        if ((! $request->user()) || (! $request->user()->isOwner())) {
            return response()->json([
                'success' => false,
                'message' => 'You are not allowed to update this app.'
            ], 401);
        }

        try {
            $json = app(ReleaseService::class)->check((string) $request->query('channel', 'stable'));
        } catch (\Throwable $e) {
            report($e);
            $json = [
                'is_available' => false,
                'current' => \Crater\Support\Updates\AppVersion::current(),
                'version' => null,
                'message' => 'marketplace_unreachable',
            ];
        }

        return response()->json($json);
    }
}
