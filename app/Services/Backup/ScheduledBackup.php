<?php

namespace Crater\Services\Backup;

use Crater\Support\Cron\CronLease;

/**
 * Scheduled encrypted backup, triggered over HTTP (GET|POST /internal/cron/backup) because Vercel has
 * no cron daemon. Same lease pattern as SchedulerRunner: a TTL lease so two triggers never overlap.
 *
 * Safety rules enforced here (not left to configuration luck):
 *  - BACKUP_DISK must name a private disk that is NOT the media disk (BackupService::isPrivateBackupDisk);
 *  - the export is the existing BackupService (whole platform database, AES-256-GCM, magic CRBK1). It is an
 *    operator-only disaster-recovery artefact; per-tenant exports are a different feature and never read it;
 *  - the stored object is verified (exists, non-empty) before the run is reported as ok;
 *  - retention pruning runs inside BackupService::create().
 */
class ScheduledBackup
{
    /** Longer than the Vercel function limit (300 s) so a killed run cannot be overlapped by a second one. */
    public const LEASE_SECONDS = 330;

    public function run(?BackupService $service = null): array
    {
        $disk = (string) config('backup.scheduled.disk');

        if (! BackupService::isPrivateBackupDisk($disk)) {
            return ['ok' => false, 'status' => 'not_configured', 'error' => 'BACKUP_DISK must name a private disk other than the media disk'];
        }

        try {
            $lease = new CronLease('backup');
            if (! $lease->acquire(self::LEASE_SECONDS, 0)) {
                return ['ok' => true, 'status' => 'busy'];
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 'lock_unavailable', 'error' => 'cron_leases table missing or DB down'];
        }

        $started = microtime(true);
        $result = ['ok' => false, 'status' => 'failed'];

        try {
            $service = $service ?: app(BackupService::class);
            $path = $service->create();
            $size = (int) $service->disk()->size($path);

            if ($size <= 0) {
                throw new \RuntimeException('stored backup is empty');
            }

            $result = ['ok' => true, 'status' => 'done', 'path' => $path, 'bytes' => $size];
        } catch (\Throwable $e) {
            report($e);
            $result['error'] = substr($e->getMessage(), 0, 200);
        } finally {
            $result['elapsed_ms'] = (int) round((microtime(true) - $started) * 1000);
            $lease->release($result);
        }

        return $result;
    }
}
