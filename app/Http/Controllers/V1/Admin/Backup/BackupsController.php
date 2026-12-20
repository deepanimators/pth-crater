<?php

namespace Crater\Http\Controllers\V1\Admin\Backup;

use Crater\Services\Backup\BackupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Database backups stored (encrypted) in the private media disk. Spatie's
 * laravel-backup is not used: it needs pg_dump and a writable disk, which the
 * serverless host does not have.
 */
class BackupsController extends ApiController
{
    public function index(Request $request)
    {
        $this->authorize('manage backups');

        try {
            return response()->json([
                'backups' => app(BackupService::class)->list(),
                'disks' => [config('media-library.disk_name')],
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'backups' => [],
                'error' => 'invalid_disk_credentials',
                'error_message' => $e->getMessage(),
                'disks' => [],
            ]);
        }
    }

    public function store(Request $request)
    {
        $this->authorize('manage backups');

        try {
            $path = app(BackupService::class)->create();
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Backup failed: '.$e->getMessage(),
            ], 422);
        }

        return response()->json(['success' => true, 'path' => $path]);
    }

    public function destroy($disk, Request $request)
    {
        $this->authorize('manage backups');

        $validated = $request->validate([
            'path' => ['required', 'string'],
        ]);

        if (! app(BackupService::class)->delete($validated['path'])) {
            return response()->json(['success' => false, 'message' => 'Backup not found'], 422);
        }

        return $this->respondSuccess();
    }
}
