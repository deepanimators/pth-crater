<?php

namespace Crater\Http\Controllers\V1\Admin;

use Crater\Http\Controllers\Controller;
use Crater\Services\Backup\ScheduledBackup;
use Illuminate\Http\Request;

/**
 * GET|POST /internal/cron/backup — external trigger for the scheduled encrypted backup. Guarded by
 * BACKUP_CRON_SECRET (header `X-Backup-Secret`, or `Authorization: Bearer`); 404 when no secret is configured.
 * Deliberately a different secret from CRON_SECRET so the scheduler trigger cannot start a (heavy) backup.
 */
class InternalBackupController extends Controller
{
    public function __invoke(Request $request, ScheduledBackup $backup)
    {
        $secret = (string) config('backup.scheduled.secret');
        $given = (string) ($request->header('X-Backup-Secret') ?: $request->bearerToken());

        abort_if($secret === '' || ! hash_equals($secret, $given), 404);

        $result = $backup->run();

        return response()->json($result, $result['ok'] ? 200 : 503);
    }
}
