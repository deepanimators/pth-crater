<?php

/**
 * Decrypt and unpack a database backup downloaded from Settings > Backup.
 *
 *   php scripts/restore-backup.php crater-20261220-203248.tar.gz.enc [output-dir] [--key=base64:APP_KEY]
 *
 * The key defaults to APP_KEY from ./.env. Then follow README.txt in the output
 * folder to load the files into an empty PostgreSQL database.
 */

$args = array_values(array_filter($argv, fn ($a) => ! str_starts_with($a, '--key=')));
$file = $args[1] ?? null;
$out = $args[2] ?? preg_replace('/\.tar\.gz\.enc$/', '', (string) $file);

if (! $file || ! is_file($file)) {
    fwrite(STDERR, "Usage: php scripts/restore-backup.php <backup.tar.gz.enc> [output-dir] [--key=base64:...]\n");
    exit(1);
}

$key = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--key=')) {
        $key = substr($a, 6);
    }
}
if (! $key && is_file(__DIR__.'/../.env')) {
    foreach (file(__DIR__.'/../.env') as $line) {
        if (str_starts_with($line, 'APP_KEY=')) {
            $key = trim(substr($line, 8), " \t\r\n\"'");
        }
    }
}
if (! $key) {
    fwrite(STDERR, "APP_KEY not found. Pass --key=base64:...\n");
    exit(1);
}

if (str_starts_with($key, 'base64:')) {
    $key = base64_decode(substr($key, 7));
}
$key = hash_hkdf('sha256', $key, 32, 'crater-backup-v1');

$blob = file_get_contents($file);
if (substr($blob, 0, 5) !== 'CRBK1') {
    fwrite(STDERR, "Not a Crater backup file.\n");
    exit(1);
}

$plain = openssl_decrypt(substr($blob, 33), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($blob, 5, 12), substr($blob, 17, 16));
if ($plain === false) {
    fwrite(STDERR, "Decryption failed: wrong APP_KEY or damaged file.\n");
    exit(1);
}

$tgz = sys_get_temp_dir().'/crater-restore-'.bin2hex(random_bytes(4)).'.tar.gz';
file_put_contents($tgz, $plain);

if (! is_dir($out)) {
    mkdir($out, 0700, true);
}

(new PharData($tgz))->decompress();
(new PharData(preg_replace('/\.gz$/', '', $tgz)))->extractTo($out, null, true);
@unlink($tgz);
@unlink(preg_replace('/\.gz$/', '', $tgz));

echo "Extracted to {$out}\nSee {$out}/README.txt to load it into PostgreSQL.\n";
