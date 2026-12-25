<?php

namespace Crater\Generators;

use Spatie\MediaLibrary\Support\UrlGenerator\DefaultUrlGenerator;

/**
 * Serves media through the app's /storage route when the media disk is a remote S3-compatible disk
 * (Amazon S3, Cloudflare R2, Spaces ...) without a public URL, i.e. a private bucket.
 */
class AppUrlGenerator extends DefaultUrlGenerator
{
    public function getUrl(): string
    {
        $disk = isset($this->media) && $this->media->disk ? $this->media->disk : config('media-library.disk_name');

        if (! self::servedByApp($disk)) {
            return parent::getUrl();
        }

        $path = $this->getPathRelativeToRoot();

        // Everything except the public `logo` collection gets a temporary signed URL (audit F6).
        // Expiry is rounded up to the hour so the URL is stable (browser cache) within that hour.
        if (isset($this->media) && ! in_array($this->media->collection_name, \Crater\Http\Controllers\V1\MediaController::PUBLIC_COLLECTIONS, true)) {
            $ttl = max(5, (int) config('media-library.signed_url_ttl_minutes', 720));
            $expires = now()->addMinutes($ttl)->startOfHour()->addHour();

            return \Illuminate\Support\Facades\URL::temporarySignedRoute('media.storage', $expires, ['path' => $path]);
        }

        return url('/storage/'.$path);
    }

    /**
     * True for an S3-compatible disk with no public `url`. Dynamic disks (temp_r2 ...) that are not
     * configured right now fall back to the configured media disk.
     */
    public static function servedByApp(?string $disk): bool
    {
        $config = config('filesystems.disks.'.($disk ?: config('media-library.disk_name')));

        if (! is_array($config)) {
            $config = config('filesystems.disks.'.config('media-library.disk_name'));
        }

        return is_array($config) && ($config['driver'] ?? null) === 's3' && empty($config['url']);
    }
}
