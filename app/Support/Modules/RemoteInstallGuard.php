<?php

namespace Crater\Support\Modules;

use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Stock Crater could download a ZIP from the marketplace, unzip it into the app and run it — remote
 * code execution by design, and impossible on Vercel's read-only filesystem. Modules are bundled at
 * build time now. The legacy endpoints answer 410 unless MODULES_ALLOW_REMOTE_INSTALL=true AND the
 * app runs with APP_ENV=local.
 */
class RemoteInstallGuard
{
    public static function check(): void
    {
        if (config('marketplace.allow_remote_install') && app()->environment('local')) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'success' => false,
            'error' => 'remote_install_disabled',
            'message' => 'Modules are bundled with the platform and licensed through the TUC Now marketplace; they are not installed at runtime.',
        ], 410));
    }
}
