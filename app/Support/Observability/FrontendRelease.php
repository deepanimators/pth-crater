<?php

namespace Crater\Support\Observability;

/**
 * Sentry release name for the SPA bundle, derived from the committed Vite manifest ("tucbook-fe@<main hash>").
 * The source maps are uploaded under the same name when the bundle is built, so stack traces resolve without
 * the build number having to be baked into (and changing) the bundle itself.
 */
class FrontendRelease
{
    public static function current(): ?string
    {
        try {
            $manifest = json_decode((string) @file_get_contents(public_path('build/manifest.json')), true);
            $file = $manifest['resources/scripts/main.js']['file'] ?? null;

            if ($file && preg_match('/main\.([0-9a-f]{6,})\.js$/', $file, $m)) {
                return 'tucbook-fe@'.$m[1];
            }
        } catch (\Throwable $e) {
            // observability must never break page rendering
        }

        return null;
    }
}
