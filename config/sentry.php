<?php

// Only the keys that differ from the package defaults (sentry/sentry-laravel merges the rest).
return [
    // Tag events with the deployed commit so issues can be tied to a release (Vercel exposes the SHA).
    'release' => env('SENTRY_RELEASE', env('VERCEL_GIT_COMMIT_SHA')),
];
