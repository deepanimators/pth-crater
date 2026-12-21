<?php

namespace Crater\Space;

use Artisan;
use Crater\Events\UpdateFinished;
use File;
use GuzzleHttp\Exception\RequestException;
use ZipArchive;

// Implementation taken from Akaunting - https://github.com/akaunting/akaunting
class Updater
{
    use SiteApi;

    /** Legacy entry point: the marketplace release API replaces the old Crater update server. */
    public static function checkForUpdate($installed_version)
    {
        return app(\Crater\Support\Updates\ReleaseService::class)->check();
    }

    /**
     * Local-development only (see UpdatesGuard). Downloads the signed package announced by the
     * marketplace for `$new_version` and refuses anything whose SHA-256 differs.
     */
    public static function download($new_version, $is_cmd = 0)
    {
        if (! \Crater\Support\Updates\UpdatesGuard::inPlaceAllowed()) {
            throw new \RuntimeException('updates_are_deployed');
        }

        $download = app(\Crater\Support\Updates\ReleaseService::class)->downloadFor((string) $new_version);

        if (! $download) {
            throw new \RuntimeException('release_not_available');
        }

        if (! empty($download['size']) && $download['size'] > 200 * 1024 * 1024) {
            throw new \RuntimeException('package_too_large');
        }

        $temp_dir = storage_path('app/temp-'.bin2hex(random_bytes(8)));
        File::makeDirectory($temp_dir, 0700, true);
        $zip_file_path = $temp_dir.'/upload.zip';

        $client = new \GuzzleHttp\Client(['verify' => true, 'allow_redirects' => false, 'timeout' => 300]);
        $client->request('GET', $download['url'], ['sink' => $zip_file_path]);

        if (! hash_equals($download['sha256'], hash_file('sha256', $zip_file_path))) {
            File::deleteDirectory($temp_dir);

            throw new \RuntimeException('checksum_mismatch');
        }

        return $zip_file_path;
    }

    /** Extracts into a fresh temp dir, rejecting any entry that could land outside it. */
    public static function unzip($zip_file_path)
    {
        if (! file_exists($zip_file_path)) {
            throw new \Exception('Zip file not found');
        }

        $temp_extract_dir = storage_path('app/temp2-'.bin2hex(random_bytes(8)));
        File::makeDirectory($temp_extract_dir, 0700, true);

        $zip = new ZipArchive();

        if ($zip->open($zip_file_path) !== true) {
            throw new \Exception('Invalid package');
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);

            if ($name === '' || $name[0] === '/' || str_contains($name, '..') || str_contains($name, '\\') || preg_match('/^[A-Za-z]:/', $name)) {
                $zip->close();
                File::deleteDirectory($temp_extract_dir);

                throw new \Exception('Unsafe path in package: '.$name);
            }
        }

        $zip->extractTo($temp_extract_dir);
        $zip->close();

        File::delete($zip_file_path);

        return $temp_extract_dir;
    }

    public static function copyFiles($temp_extract_dir)
    {
        $real = realpath($temp_extract_dir);
        $root = $real && is_dir($real.'/TucBook') ? $real.'/TucBook' : ($real ? $real.'/Crater' : null);

        if (! $real || strpos($real, realpath(storage_path('app'))) !== 0 || ! $root || ! is_dir($root)) {
            return false;
        }

        // Never overwrite local configuration or user data.
        foreach (['.env', 'storage', 'bootstrap/cache'] as $protected) {
            File::deleteDirectory($root.'/'.$protected);
            File::delete($root.'/'.$protected);
        }

        if (! File::copyDirectory($root, base_path())) {
            return false;
        }

        // Delete temp directory
        File::deleteDirectory($temp_extract_dir);

        return true;
    }

    public static function deleteFiles($json)
    {
        $files = json_decode($json);

        foreach ((array) $files as $file) {
            // only plain relative paths inside the app, never configuration or data
            if (! is_string($file) || str_contains($file, '..') || $file === '' || $file[0] === '/' || preg_match('#^(\.env|storage/|bootstrap/cache/)#', $file)) {
                continue;
            }
            \File::delete(base_path($file));
        }

        return true;
    }

    public static function migrateUpdate()
    {
        Artisan::call('migrate --force');

        return true;
    }

    public static function finishUpdate($installed, $version)
    {
        event(new UpdateFinished($installed, $version));

        return [
            'success' => true,
            'error' => false,
            'data' => [],
        ];
    }
}
