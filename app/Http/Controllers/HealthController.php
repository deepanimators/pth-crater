<?php

namespace Crater\Http\Controllers;

use Illuminate\Support\Facades\DB;

/**
 * GET /health — uptime probe. Answers 200 {"status":"ok"} when the database answers `select 1`,
 * 503 {"status":"degraded"} otherwise. Exposes no secrets, versions, hostnames or tenant data and is never cached.
 */
class HealthController extends Controller
{
    public function __invoke()
    {
        $ok = true;
        $started = microtime(true);

        try {
            DB::select('select 1');
        } catch (\Throwable $e) {
            $ok = false;
        }

        return response()->json([
            'status' => $ok ? 'ok' : 'degraded',
            'checks' => ['database' => $ok ? 'ok' : 'fail'],
            'db_ms' => (int) round((microtime(true) - $started) * 1000),
        ], $ok ? 200 : 503)->header('Cache-Control', 'no-store');
    }
}
