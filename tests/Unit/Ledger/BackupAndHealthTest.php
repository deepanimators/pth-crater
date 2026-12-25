<?php

namespace Tests\Unit\Ledger;

use Crater\Services\Backup\BackupService;
use Crater\Services\Backup\ScheduledBackup;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Tests\Support\SqliteTestCase;

/** Scheduled backup guards, retention policy, trigger secret, /health. No bucket or Postgres is touched. */
class BackupAndHealthTest extends SqliteTestCase
{
    private function backups(array $ageDays): array
    {
        $now = strtotime('2026-12-25 03:00:00');
        $out = [];
        foreach ($ageDays as $i => $d) {
            $out[] = ['path' => 'backups/crater-'.$i.'.tar.gz.enc', 'created_at' => date('Y-m-d H:i:s', $now - $d * 86400), 'size' => '1 MB'];
        }

        return $out;
    }

    public function test_prune_keeps_newest_n(): void
    {
        $list = $this->backups(range(0, 9)); // newest first
        $this->assertSame(['backups/crater-7.tar.gz.enc', 'backups/crater-8.tar.gz.enc', 'backups/crater-9.tar.gz.enc'],
            BackupService::pruneCandidates($list, 7, 0, strtotime('2026-12-25 03:00:00')));
        $this->assertSame([], BackupService::pruneCandidates($list, 30, 0, strtotime('2026-12-25 03:00:00')));
    }

    public function test_prune_by_age_never_goes_below_the_newest_seven(): void
    {
        $now = strtotime('2026-12-25 03:00:00');
        $old = $this->backups([100, 101, 102, 103, 104, 105, 106, 107, 108]); // an outage: all ancient
        $this->assertCount(2, BackupService::pruneCandidates($old, 30, 35, $now), 'newest 7 survive');

        $mixed = $this->backups([0, 1, 2, 3, 4, 5, 6, 7, 40, 90]);
        $this->assertSame(['backups/crater-8.tar.gz.enc', 'backups/crater-9.tar.gz.enc'], BackupService::pruneCandidates($mixed, 30, 35, $now));
    }

    public function test_backup_disk_must_be_private_and_separate(): void
    {
        config(['media-library.disk_name' => 'r2', 'filesystems.disks.r2_backup' => ['driver' => 's3', 'visibility' => 'private']]);
        $this->assertTrue(BackupService::isPrivateBackupDisk('r2_backup'));

        $this->assertFalse(BackupService::isPrivateBackupDisk(null));
        $this->assertFalse(BackupService::isPrivateBackupDisk(''));
        $this->assertFalse(BackupService::isPrivateBackupDisk('r2'), 'the media disk is not a separate bucket');
        $this->assertFalse(BackupService::isPrivateBackupDisk('public'));
        $this->assertFalse(BackupService::isPrivateBackupDisk('does_not_exist'));

        config(['filesystems.disks.pub_url' => ['driver' => 's3', 'url' => 'https://cdn.example']]);
        $this->assertFalse(BackupService::isPrivateBackupDisk('pub_url'), 'a public URL disables the disk');
        config(['filesystems.disks.pub_vis' => ['driver' => 's3', 'visibility' => 'public']]);
        $this->assertFalse(BackupService::isPrivateBackupDisk('pub_vis'));
        config(['filesystems.disks.in_public' => ['driver' => 'local', 'root' => public_path('x')]]);
        $this->assertFalse(BackupService::isPrivateBackupDisk('in_public'));
        config(['filesystems.disks.priv_local' => ['driver' => 'local', 'root' => storage_path('app/backups-private')]]);
        $this->assertTrue(BackupService::isPrivateBackupDisk('priv_local'));
    }

    public function test_scheduled_backup_refuses_without_a_private_disk(): void
    {
        config(['backup.scheduled.disk' => null]);
        $r = (new ScheduledBackup())->run();
        $this->assertFalse($r['ok']);
        $this->assertSame('not_configured', $r['status']);

        config(['backup.scheduled.disk' => config('media-library.disk_name', 'local')]);
        $this->assertSame('not_configured', (new ScheduledBackup())->run()['status'], 'media disk refused');
    }

    public function test_scheduled_backup_runs_against_an_injected_service_and_releases_the_lease(): void
    {
        config(['filesystems.disks.priv_local' => ['driver' => 'local', 'root' => sys_get_temp_dir().'/tucbook-backup-test'], 'backup.scheduled.disk' => 'priv_local']);

        $service = new class extends BackupService {
            public function create(): string
            {
                $this->disk()->put('backups/crater-20261225-030000.tar.gz.enc', 'CRBK1xxxx');

                return 'backups/crater-20261225-030000.tar.gz.enc';
            }
        };

        $r = (new ScheduledBackup())->run($service);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame('done', $r['status']);
        $this->assertSame(9, $r['bytes']);

        // lease released: an immediate second run is not "busy"
        $this->assertSame('done', (new ScheduledBackup())->run($service)['status']);
        $service->disk()->delete('backups/crater-20261225-030000.tar.gz.enc');
    }

    private function call(string $uri, array $headers = []): \Symfony\Component\HttpFoundation\Response
    {
        $kernel = $this->app->make(Kernel::class);
        $request = Request::create($uri, 'GET');
        foreach ($headers as $k => $v) {
            $request->headers->set($k, $v);
        }

        return $kernel->handle($request);
    }

    public function test_backup_trigger_is_404_without_secret_and_with_a_wrong_one(): void
    {
        config(['backup.scheduled.secret' => '']);
        $this->assertSame(404, $this->call('/internal/cron/backup', ['X-Backup-Secret' => 'x'])->getStatusCode());

        config(['backup.scheduled.secret' => 'topsecret']);
        $this->assertSame(404, $this->call('/internal/cron/backup', ['X-Backup-Secret' => 'nope'])->getStatusCode());
        $this->assertSame(404, $this->call('/internal/cron/backup')->getStatusCode());

        // correct secret reaches the runner, which refuses because no private disk is configured
        config(['backup.scheduled.disk' => null]);
        $res = $this->call('/internal/cron/backup', ['X-Backup-Secret' => 'topsecret']);
        $this->assertSame(503, $res->getStatusCode());
        $this->assertStringContainsString('not_configured', $res->getContent());
    }

    public function test_health_answers_ok_without_leaking_anything(): void
    {
        $res = $this->call('/health');

        $this->assertSame(200, $res->getStatusCode());
        $body = json_decode($res->getContent(), true);
        $this->assertSame('ok', $body['status']);
        $this->assertSame('ok', $body['checks']['database']);
        $this->assertSame(['status', 'checks', 'db_ms'], array_keys($body));
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
    }
}
