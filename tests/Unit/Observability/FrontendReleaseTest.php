<?php

namespace Tests\Unit\Observability;

use Crater\Support\Observability\FrontendRelease;
use Tests\TestCase;

class FrontendReleaseTest extends TestCase
{
    public function test_release_is_derived_from_the_committed_manifest_entry()
    {
        $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true);
        preg_match('/main\.([0-9a-f]+)\.js$/', $manifest['resources/scripts/main.js']['file'], $m);

        $this->assertSame('tucbook-fe@'.$m[1], FrontendRelease::current());
    }

    public function test_backend_release_falls_back_to_the_vercel_commit_sha()
    {
        $this->assertSame(
            env('SENTRY_RELEASE', env('VERCEL_GIT_COMMIT_SHA')),
            config('sentry.release')
        );
    }
}
