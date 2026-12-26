<?php

namespace Crater\Http\Controllers\V1\Admin;

use Crater\Http\Controllers\Controller;
use Crater\Support\Cron\HubSignedRequest;
use Crater\Support\Cron\SchedulerRunner;
use Illuminate\Http\Request;

/**
 * GET|POST /internal/cron/run — HTTP scheduler for hosts without cron (Vercel). Guarded by CRON_SECRET
 * (`Authorization: Bearer` as sent by Vercel Cron, or `X-Cron-Secret`); 404 when no secret is configured.
 */
class InternalCronController extends Controller
{
    public function __invoke(Request $request, SchedulerRunner $runner)
    {
        $secret = (string) config('cron.secret');
        $given = (string) ($request->bearerToken() ?: $request->header('X-Cron-Secret'));

        $viaSecret = $secret !== '' && hash_equals($secret, $given);
        abort_if(! $viaSecret && ! HubSignedRequest::valid($request), 404);

        $result = $runner->run(null, (float) config('cron.lock_wait', 3));

        return response()->json($result, $result['ok'] ? 200 : 503);
    }
}
