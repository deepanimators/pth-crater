<?php

namespace Crater\Generators;

use Spatie\MediaLibrary\Support\UrlGenerator\DefaultUrlGenerator;

/**
 * Serves media through the app's /storage route when the media disk is remote
 * and private (e.g. Cloudflare R2 without a public bucket URL).
 */
class AppUrlGenerator extends DefaultUrlGenerator
{
    public function getUrl(): string
    {
        if (config('media-library.disk_name') !== 's3' || config('filesystems.disks.s3.url')) {
            return parent::getUrl();
        }

        return url('/storage/'.$this->getPathRelativeToRoot());
    }
}
