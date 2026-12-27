<?php

namespace Crater\Services\Uploads;

use Crater\Models\Expense;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Presigned uploads for files that do not fit the 64 KB edge body limit. The client PUTs the file straight to the private bucket
 * (Cloudflare R2 over the S3 API) and then calls confirm, where the SERVER re-checks what actually landed (existence, size, magic bytes)
 * before attaching it. Object keys are generated here (`uploads/<company_id>/...`) and remembered in upload_intents, so confirm never
 * accepts a client-supplied key and one tenant can never name another tenant's object.
 */
class UploadService
{
    public const PURPOSE_EXPENSE_RECEIPT = 'expense_receipt';

    /** magic bytes of the allowed types */
    private const MAGIC = [
        'image/jpeg' => ["\xFF\xD8\xFF"],
        'image/png' => ["\x89PNG\r\n\x1A\n"],
        'image/gif' => ['GIF87a', 'GIF89a'],
        'application/pdf' => ['%PDF-'],
    ];

    public function diskName(): string
    {
        $configured = config('mobile.uploads.disk');
        if ($configured) {
            return (string) $configured;
        }

        return config('filesystems.disks.r2.bucket') ? 'r2' : (string) config('media-library.disk_name', 'public');
    }

    public function allowedTypes(): array
    {
        return (array) config('mobile.uploads.allowed_types', []);
    }

    public function maxBytes(): int
    {
        return max(1, (int) config('mobile.uploads.max_bytes'));
    }

    /**
     * @return array{upload_id:string,method:string,url:string,headers:array,expires_at:string,max_bytes:int,expires_in:int}
     */
    public function presign(int $companyId, int $userId, string $purpose, string $contentType, int $size, ?string $originalName): array
    {
        $ext = $this->allowedTypes()[$contentType];
        $id = (string) Str::uuid();
        $key = 'uploads/'.$companyId.'/'.now()->format('Ym').'/'.$id.'.'.$ext;
        $disk = $this->diskName();
        $seconds = max(30, (int) config('mobile.uploads.expiry_seconds', 300));
        $expires = now()->addSeconds($seconds);

        $url = $this->s3Adapter($disk) ? $this->presignS3($disk, $key, $contentType, $expires) : $this->localUrl($id, $expires);

        DB::table('upload_intents')->insert([
            'id' => $id, 'company_id' => $companyId, 'user_id' => $userId, 'purpose' => $purpose, 'disk' => $disk, 'object_key' => $key,
            'content_type' => $contentType, 'size' => $size, 'original_name' => $originalName ? mb_substr($originalName, 0, 120) : null,
            'status' => 'pending', 'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [
            'upload_id' => $id,
            'method' => 'PUT',
            'url' => $url,
            'headers' => ['Content-Type' => $contentType],
            'expires_at' => $expires->toIso8601String(),
            'expires_in' => $seconds,
            'max_bytes' => $this->maxBytes(),
        ];
    }

    /** The intent, only for the company and user that created it (anything else answers null = 404). */
    public function intent(string $id, int $companyId, int $userId)
    {
        return DB::table('upload_intents')->where('id', $id)->where('company_id', $companyId)->where('user_id', $userId)->first();
    }

    /**
     * Server-side checks of the stored object. On a failure the object is deleted and the intent rejected.
     *
     * @return string|null error code (`upload_missing`, `upload_too_large`, `upload_size_mismatch`, `upload_type_mismatch`) or null when valid
     */
    public function validateObject($intent): ?string
    {
        $disk = Storage::disk($intent->disk);

        if (! $disk->exists($intent->object_key)) {
            return 'upload_missing';
        }

        $size = (int) $disk->size($intent->object_key);
        $error = null;
        if ($size > $this->maxBytes()) {
            $error = 'upload_too_large';
        } elseif ($size !== (int) $intent->size) {
            $error = 'upload_size_mismatch';
        } elseif (! $this->magicMatches($intent->disk, $intent->object_key, $intent->content_type)) {
            $error = 'upload_type_mismatch';
        }

        if ($error) {
            $disk->delete($intent->object_key);
            DB::table('upload_intents')->where('id', $intent->id)->update(['status' => 'rejected', 'updated_at' => now()]);
        }

        return $error;
    }

    /** Move the validated object into the expense's `receipts` media collection and remove the staged copy. */
    public function attachToExpense($intent, Expense $expense, bool $replace): \Spatie\MediaLibrary\MediaCollections\Models\Media
    {
        if ($replace) {
            $expense->clearMediaCollection('receipts');
        }

        $ext = $this->allowedTypes()[$intent->content_type];
        $base = $intent->original_name ? pathinfo($intent->original_name, PATHINFO_FILENAME) : 'receipt';
        $base = trim(preg_replace('/[^A-Za-z0-9_-]+/', '-', $base), '-') ?: 'receipt';

        $media = $expense->addMediaFromDisk($intent->object_key, $intent->disk)
            ->usingFileName(mb_substr($base, 0, 80).'-'.substr($intent->id, 0, 8).'.'.$ext)
            ->toMediaCollection('receipts');

        $disk = Storage::disk($intent->disk);
        if ($disk->exists($intent->object_key)) {
            $disk->delete($intent->object_key);
        }

        DB::table('upload_intents')->where('id', $intent->id)->update([
            'status' => 'confirmed', 'expense_id' => $expense->id, 'media_id' => $media->id, 'confirmed_at' => now(), 'updated_at' => now(),
        ]);

        return $media;
    }

    public function localDriverAllowed(): bool
    {
        $flag = config('mobile.uploads.allow_local_driver');

        return $flag === null ? ! app()->environment('production') : filter_var($flag, FILTER_VALIDATE_BOOLEAN);
    }

    // ------------------------------------------------------------------------------ internals

    protected function magicMatches(string $diskName, string $key, string $contentType): bool
    {
        $stream = Storage::disk($diskName)->readStream($key);
        if (! $stream) {
            return false;
        }
        $head = (string) fread($stream, 16);
        fclose($stream);

        foreach (self::MAGIC[$contentType] ?? [] as $magic) {
            if (strncmp($head, $magic, strlen($magic)) === 0) {
                return true;
            }
        }

        return false;
    }

    /** @return \League\Flysystem\AwsS3v3\AwsS3Adapter|null */
    protected function s3Adapter(string $disk)
    {
        $adapter = Storage::disk($disk)->getDriver()->getAdapter();
        if (method_exists($adapter, 'getAdapter')) { // CachedAdapter
            $adapter = $adapter->getAdapter();
        }

        return $adapter instanceof \League\Flysystem\AwsS3v3\AwsS3Adapter ? $adapter : null;
    }

    protected function presignS3(string $disk, string $key, string $contentType, $expires): string
    {
        $adapter = $this->s3Adapter($disk);
        $client = $adapter->getClient();
        $command = $client->getCommand('PutObject', [
            'Bucket' => $adapter->getBucket(),
            'Key' => $adapter->applyPathPrefix($key),
            'ContentType' => $contentType,
        ]);

        return (string) $client->createPresignedRequest($command, $expires)->getUri();
    }

    protected function localUrl(string $id, $expires): string
    {
        if (! $this->localDriverAllowed()) {
            throw new \RuntimeException('Uploads need an S3/R2 disk (set UPLOADS_DISK=r2).');
        }

        return URL::temporarySignedRoute('uploads.local', $expires, ['upload' => $id]);
    }
}
