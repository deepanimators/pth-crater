<?php

namespace Crater\Http\Controllers\V1\Admin\Backup;

use Crater\Services\Backup\BackupService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Streams the stored backup as-is (still encrypted). Decrypt it with
 * `php scripts/restore-backup.php`.
 */
class DownloadBackupController extends ApiController
{
    // Serverless response bodies are capped (~4.5 MB).
    private const MAX_BYTES = 4400000;

    public function __invoke(Request $request)
    {
        $this->authorize('manage backups');

        $validated = $request->validate([
            'path' => ['required', 'string'],
        ]);

        $path = $validated['path'];
        $disk = app(BackupService::class)->disk();

        if (! BackupService::isValidPath($path) || ! $disk->exists($path)) {
            return response('Backup not found', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $size = $disk->size($path);

        if ($size > self::MAX_BYTES) {
            return response(
                'This backup is larger than the hosting download limit. Download it from the R2 bucket (backups/ folder).',
                Response::HTTP_REQUEST_ENTITY_TOO_LARGE
            );
        }

        return response()->stream(function () use ($disk, $path) {
            $stream = $disk->readStream($path);
            fpassthru($stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => $size,
            'Content-Disposition' => 'attachment; filename="'.basename($path).'"',
        ]);
    }
}
