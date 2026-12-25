<?php

namespace Crater\Services\Backup;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Database backups that work on read-only, binary-less hosts (Vercel).
 *
 * A backup is a logical export of every public table (schema + data + manifest),
 * packed as tar.gz and encrypted with AES-256-GCM before it is written to the
 * `backups/` folder of the media disk (private R2 bucket in production).
 *
 * File layout: "CRBK1" | iv (12) | tag (16) | ciphertext.
 * Key: HKDF-SHA256 of the raw APP_KEY, info "crater-backup-v1".
 * Restore with: php scripts/restore-backup.php <file>
 */
class BackupService
{
    /** @var \Illuminate\Database\Connection dedicated export connection */
    protected $conn;

    public const DIRECTORY = 'backups';
    public const MAGIC = 'CRBK1';
    public const KEEP = 30;
    public const MIN_KEEP = 7;

    /** Disk name backups are written to: BACKUP_DISK when set (separate private bucket), else the media disk. */
    public static function diskName(): string
    {
        return (string) (config('backup.scheduled.disk') ?: config('media-library.disk_name', 'local'));
    }

    public function disk(): Filesystem
    {
        return Storage::disk(self::diskName());
    }

    /**
     * A backup disk is acceptable only if it is configured, is not the media disk and cannot be public:
     * no public visibility, no public `url`, and (local driver) not inside the public paths.
     */
    public static function isPrivateBackupDisk(?string $name): bool
    {
        if (! $name || $name === config('media-library.disk_name', 'local') || in_array($name, ['public', 'media'], true)) {
            return false;
        }

        $cfg = config('filesystems.disks.'.$name);

        if (! is_array($cfg) || empty($cfg['driver'])) {
            return false;
        }

        if (($cfg['visibility'] ?? 'private') === 'public' || ! empty($cfg['url'])) {
            return false;
        }

        if ($cfg['driver'] === 'local') {
            $root = rtrim((string) ($cfg['root'] ?? ''), '/');

            return $root !== '' && strpos($root, rtrim(public_path(), '/')) !== 0 && strpos($root, storage_path('app/public')) !== 0;
        }

        return true;
    }

    public static function isValidPath(string $path): bool
    {
        return (bool) preg_match('#^'.self::DIRECTORY.'/crater-\d{8}-\d{6}\.tar\.gz\.enc$#', $path);
    }

    /**
     * Export, encrypt and upload a backup. Returns the stored path.
     */
    public function create(): string
    {
        $archive = $this->buildArchive();
        $path = self::DIRECTORY.'/crater-'.date('Ymd-His').'.tar.gz.enc';

        $this->disk()->put($path, $this->encrypt($archive), 'private');
        $this->prune();

        return $path;
    }

    public function list(): array
    {
        $disk = $this->disk();
        $backups = [];

        foreach ($disk->files(self::DIRECTORY) as $path) {
            if (! self::isValidPath($path)) {
                continue;
            }

            $backups[] = [
                'path' => $path,
                'created_at' => date('Y-m-d H:i:s', $disk->lastModified($path)),
                'size' => self::humanSize($disk->size($path)),
            ];
        }

        usort($backups, function ($a, $b) {
            return strcmp($b['path'], $a['path']);
        });

        return $backups;
    }

    public function delete(string $path): bool
    {
        return self::isValidPath($path) && $this->disk()->exists($path) && $this->disk()->delete($path);
    }

    public function prune(): void
    {
        $keep = (int) config('backup.scheduled.keep', self::KEEP) ?: self::KEEP;
        $days = (int) config('backup.scheduled.retain_days', 0);

        foreach (self::pruneCandidates($this->list(), $keep, $days, time()) as $path) {
            $this->disk()->delete($path);
        }
    }

    /**
     * Pure retention policy. $backups is newest first (as list() returns). Only the newest $keep files
     * stay. With $retainDays > 0 a file older than that many days also goes, but the newest MIN_KEEP
     * are never removed, so a long outage of the trigger cannot empty the bucket.
     *
     * @return array<int,string> paths to delete
     */
    public static function pruneCandidates(array $backups, int $keep, int $retainDays, int $now): array
    {
        $out = [];

        foreach (array_values($backups) as $i => $b) {
            $age = $now - strtotime((string) $b['created_at']);

            if ($i >= $keep || ($retainDays > 0 && $i >= self::MIN_KEEP && $age > $retainDays * 86400)) {
                $out[] = $b['path'];
            }
        }

        return $out;
    }

    public static function humanSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = $bytes > 0 ? (int) floor(log($bytes, 1024)) : 0;
        $i = min($i, count($units) - 1);

        return round($bytes / pow(1024, $i), 2).' '.$units[$i];
    }

    // ---------------------------------------------------------------- crypto

    public static function key(): string
    {
        $key = (string) config('app.key');

        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7));
        }

        if ($key === '') {
            throw new RuntimeException('APP_KEY is not set.');
        }

        return hash_hkdf('sha256', $key, 32, 'crater-backup-v1');
    }

    public function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);

        if ($cipher === false) {
            throw new RuntimeException('Backup encryption failed.');
        }

        return self::MAGIC.$iv.$tag.$cipher;
    }

    public static function decrypt(string $blob, string $key): string
    {
        if (substr($blob, 0, 5) !== self::MAGIC) {
            throw new RuntimeException('Not a Crater backup file.');
        }

        $plain = openssl_decrypt(substr($blob, 33), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($blob, 5, 12), substr($blob, 17, 16));

        if ($plain === false) {
            throw new RuntimeException('Decryption failed (wrong APP_KEY or damaged file).');
        }

        return $plain;
    }

    // ---------------------------------------------------------------- export

    protected function buildArchive(): string
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            throw new RuntimeException('Database export currently supports PostgreSQL only.');
        }

        // Dedicated connection: the request may already be inside a transaction (audit/ledger hooks),
        // and SET TRANSACTION fails (aborting everything after it) unless it is the first statement.
        config(['database.connections.backup_export' => config('database.connections.'.config('database.default'))]);
        DB::purge('backup_export');
        $this->conn = DB::connection('backup_export');
        $pdo = $this->conn->getPdo();

        $this->conn->beginTransaction();

        try {
            $this->conn->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            $files = $this->export($pdo);
        } finally {
            $this->conn->rollBack();
            DB::disconnect('backup_export');
        }

        $tar = '';
        foreach ($files as $name => $content) {
            $tar .= self::tarEntry($name, $content);
        }
        $tar .= str_repeat("\0", 1024);

        return function_exists('gzencode') ? gzencode($tar, 6) : $tar;
    }

    protected function export(\PDO $pdo): array
    {
        $stamp = date('Ymd-His');
        $tables = array_map(function ($r) {
            return $r->table_name;
        }, $this->conn->select("select table_name from information_schema.tables where table_schema='public' and table_type='BASE TABLE' order by 1"));

        $sequences = $this->conn->select("select sequencename, data_type, start_value, increment_by, last_value from pg_sequences where schemaname='public'");

        $ddl = ["-- Crater database export {$stamp} (schema)", "SET client_encoding = 'UTF8';", ''];

        foreach ($sequences as $s) {
            $ddl[] = sprintf('CREATE SEQUENCE IF NOT EXISTS public."%s" AS %s START %d INCREMENT %d;', $s->sequencename, $s->data_type, $s->start_value, $s->increment_by);
        }

        // One round trip for every table's columns (each query costs a network hop).
        $columns = [];
        foreach ($this->conn->select(
            "select c.relname as t, a.attname as n, format_type(a.atttypid,a.atttypmod) as ty, a.attnotnull as nn, pg_get_expr(d.adbin,d.adrelid) as df
             from pg_attribute a
             join pg_class c on c.oid=a.attrelid and c.relkind='r' and c.relnamespace='public'::regnamespace
             left join pg_attrdef d on d.adrelid=a.attrelid and d.adnum=a.attnum
             where a.attnum>0 and not a.attisdropped order by c.relname, a.attnum"
        ) as $c) {
            $columns[$c->t][] = '  "'.$c->n.'" '.$c->ty.($c->df ? ' DEFAULT '.$c->df : '').($c->nn ? ' NOT NULL' : '');
        }

        foreach ($tables as $t) {
            $ddl[] = 'CREATE TABLE public."'.$t."\" (\n".implode(",\n", $columns[$t] ?? [])."\n);";
        }

        $constraints = [];
        foreach ($this->conn->select("select conrelid::regclass::text as rel, conname, pg_get_constraintdef(oid) as def from pg_constraint
                             where connamespace='public'::regnamespace and contype not in ('n','t') order by (contype='f'), conname") as $c) {
            $constraints[] = 'ALTER TABLE '.$c->rel.' ADD CONSTRAINT "'.$c->conname.'" '.$c->def.';';
        }

        foreach ($this->conn->select("select indexdef from pg_indexes where schemaname='public'
                             and indexname not in (select conname from pg_constraint where connamespace='public'::regnamespace) order by 1") as $i) {
            $constraints[] = $i->indexdef.';';
        }

        // Functions and triggers (audit_logs append-only guard, ledger balance guard) are loaded AFTER the data.
        $triggerSql = [];
        foreach ($this->conn->select("select distinct p.proname, pg_get_functiondef(p.oid) as def from pg_trigger t
                             join pg_proc p on p.oid=t.tgfoid join pg_class c on c.oid=t.tgrelid
                             where not t.tgisinternal and c.relnamespace='public'::regnamespace and p.pronamespace='public'::regnamespace order by 1") as $f) {
            $triggerSql[] = rtrim($f->def).';';
        }
        foreach ($this->conn->select("select pg_get_triggerdef(t.oid) as def from pg_trigger t join pg_class c on c.oid=t.tgrelid
                             where not t.tgisinternal and c.relnamespace='public'::regnamespace order by c.relname, t.tgname") as $tr) {
            $triggerSql[] = $tr->def.';';
        }

        $files = [];
        $counts = [];

        foreach ($tables as $t) {
            // PDO wraps the NULL marker in E'...', so the backslash must be doubled to yield \N
            $rows = $pdo->pgsqlCopyToArray('public."'.$t.'"', "\t", '\\\\N') ?: [];
            $files['data/'.$t.'.tsv'] = implode('', $rows);
            $counts[$t] = count($rows); // one COPY line per row, same snapshot
        }

        $setvals = [];
        foreach ($sequences as $s) {
            $called = $s->last_value !== null;
            $setvals[] = sprintf("SELECT setval('public.\"%s\"', %d, %s);", $s->sequencename, $called ? $s->last_value : $s->start_value, $called ? 'true' : 'false');
        }

        $files['schema.sql'] = implode("\n", $ddl)."\n";
        $files['constraints_indexes.sql'] = implode("\n", $constraints)."\n";
        $files['sequences.sql'] = implode("\n", $setvals)."\n";
        $files['triggers.sql'] = implode("\n\n", $triggerSql)."\n";
        $files['manifest.json'] = json_encode(['created' => $stamp, 'format' => 'crater-backup-v1', 'tables' => $counts], JSON_PRETTY_PRINT);
        $files['README.txt'] = <<<TXT
Crater database export {$stamp}
Restore into an EMPTY Postgres database (from this folder):
  psql DB -f schema.sql
  for f in data/*.tsv; do t=\$(basename \$f .tsv); psql DB -c "\\copy public.\\"\$t\\" FROM '\$f'"; done
  psql DB -f constraints_indexes.sql
  psql DB -f sequences.sql
  psql DB -f triggers.sql          (functions + triggers, e.g. append-only audit log and ledger balance guard)
manifest.json lists the row count of every table at backup time.
TXT;

        return $files;
    }

    protected static function tarEntry(string $name, string $data): string
    {
        $size = strlen($data);
        $h = str_pad($name, 100, "\0")
            .sprintf('%07o', 0644)."\0".sprintf('%07o', 0)."\0".sprintf('%07o', 0)."\0"
            .sprintf('%011o', $size)."\0".sprintf('%011o', time())."\0"
            .'        '.'0'.str_repeat("\0", 100).'ustar'."\0".'00'.str_repeat("\0", 32 + 32 + 8 + 8 + 155);
        $h = str_pad($h, 512, "\0");

        $sum = 0;
        foreach (str_split($h) as $ch) {
            $sum += ord($ch);
        }
        $h = substr_replace($h, sprintf('%06o', $sum)."\0 ", 148, 8);

        return $h.$data.str_repeat("\0", (512 - $size % 512) % 512);
    }
}
