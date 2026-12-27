<?php

namespace Crater\Http\Controllers\V1\Admin\Mobile;

use Crater\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * GET /api/v1/app/version-policy?platform=ios|android&version=6.0.3
 * Public on purpose (the app asks before sign-in) and free of secrets: it only reflects env-driven configuration, so a mandatory
 * update can be switched on without an app release. force_update = the flag is set OR `version` is below `minimum`.
 */
class AppVersionPolicyController extends Controller
{
    public function __invoke(Request $request)
    {
        $data = $request->validate([
            'platform' => 'required|in:ios,android',
            'version' => ['nullable', 'string', 'max:32', 'regex:/^\d+(\.\d+){0,3}([\-+][0-9A-Za-z.\-]+)?$/'],
        ]);

        $policy = (array) config('mobile.version_policy.'.$data['platform'], []);
        $minimum = (string) ($policy['minimum'] ?? '0.0.0') ?: '0.0.0';
        $latest = (string) ($policy['latest'] ?? '') ?: $minimum;
        $version = $data['version'] ?? null;

        $belowMinimum = $version !== null && version_compare($version, $minimum, '<');
        $force = (bool) ($policy['force_update'] ?? false) || $belowMinimum;

        return response()->json([
            'platform' => $data['platform'],
            'minimum' => $minimum,
            'latest' => $latest,
            'store_url' => ($policy['store_url'] ?? '') ?: null,
            'force_update' => $force,
            'update_available' => $version !== null && version_compare($version, $latest, '<'),
        ])->header('Cache-Control', 'public, max-age=60');
    }
}
