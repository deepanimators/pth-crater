<?php

namespace Crater\Models;

use Crater\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

class FileDisk extends Model
{
    use HasFactory;
    public const DISK_TYPE_SYSTEM = 'SYSTEM';
    public const DISK_TYPE_REMOTE = 'REMOTE';

    /** Shown instead of stored secrets; sending it back on update keeps the stored value. */
    public const CREDENTIALS_MASK = '********';

    /** Credential keys that are never returned by the API in clear text. */
    public const SECRET_KEYS = ['secret', 'token'];

    /** Wrapper key of the encrypted credentials payload stored in the JSON column. */
    protected const ENCRYPTED_KEY = '__enc';

    /** S3-compatible drivers that are verified with a real bucket round trip. */
    protected const S3_COMPATIBLE = ['s3', 'doSpaces', 'r2'];

    /** Result of the last checkCredentials() call (code + human message). */
    protected static $lastCheck = null;

    protected $guarded = [
        'id',
    ];

    protected $casts = [
        'set_as_default' => 'boolean',
    ];

    /**
     * Credentials are encrypted at rest ({"__enc": "<payload>"} is still valid JSON for the json
     * column). Rows written before this change hold plain JSON and keep working.
     */
    public function setCredentialsAttribute($value)
    {
        $plain = is_string($value) ? $value : json_encode($value);

        $this->attributes['credentials'] = json_encode([
            self::ENCRYPTED_KEY => Crypt::encryptString($plain),
        ]);
    }

    /** Always returns the plain JSON string (decrypting when needed). */
    public function getCredentialsAttribute($value)
    {
        return self::decryptCredentials($value);
    }

    public static function decryptCredentials($raw): string
    {
        if ($raw === null || $raw === '') {
            return '{}';
        }

        if (! is_string($raw)) {
            return json_encode($raw);
        }

        $decoded = json_decode($raw, true);

        if (is_array($decoded) && count($decoded) === 1 && isset($decoded[self::ENCRYPTED_KEY])) {
            try {
                return Crypt::decryptString($decoded[self::ENCRYPTED_KEY]);
            } catch (\Throwable $e) {
                report($e);

                return '{}';
            }
        }

        return $raw;
    }

    /** Credentials as an array, secrets in clear text (server side use only). */
    public function credentialsArray(): array
    {
        $data = json_decode($this->credentials, true);

        return is_array($data) ? $data : [];
    }

    /** JSON string safe to return to the browser: secrets replaced by the mask. */
    public function maskedCredentials(): string
    {
        $data = $this->credentialsArray();

        foreach (self::SECRET_KEYS as $key) {
            if (! empty($data[$key])) {
                $data[$key] = self::CREDENTIALS_MASK;
            }
        }

        return json_encode($data);
    }

    /**
     * On update the browser sends the mask back for untouched secrets: keep the stored values.
     */
    public function mergeMaskedCredentials($incoming): array
    {
        $incoming = is_array($incoming) ? $incoming : (array) $incoming;
        $stored = $this->credentialsArray();

        foreach (self::SECRET_KEYS as $key) {
            if (array_key_exists($key, $incoming) && ($incoming[$key] === self::CREDENTIALS_MASK || $incoming[$key] === '' || $incoming[$key] === null) && isset($stored[$key])) {
                $incoming[$key] = $stored[$key];
            }
        }

        return $incoming;
    }

    public function scopeWhereOrder($query, $orderByField, $orderBy)
    {
        $query->orderBy($orderByField, $orderBy);
    }

    public function scopeFileDisksBetween($query, $start, $end)
    {
        return $query->whereBetween(
            'file_disks.created_at',
            [$start->format('Y-m-d'), $end->format('Y-m-d')]
        );
    }

    public function scopeWhereSearch($query, $search)
    {
        foreach (explode(' ', $search) as $term) {
            $query->where('name', like_op(), '%'.$term.'%')
                ->orWhere('driver', like_op(), '%'.$term.'%');
        }
    }

    public function scopePaginateData($query, $limit)
    {
        if ($limit == 'all') {
            return $query->get();
        }

        return $query->paginate($limit);
    }

    public function scopeApplyFilters($query, array $filters)
    {
        $filters = collect($filters);
        if ($filters->get('search')) {
            $query->whereSearch($filters->get('search'));
        }

        if ($filters->get('from_date') && $filters->get('to_date')) {
            $start = Carbon::createFromFormat('Y-m-d', $filters->get('from_date'));
            $end = Carbon::createFromFormat('Y-m-d', $filters->get('to_date'));
            $query->fileDisksBetween($start, $end);
        }

        if ($filters->get('orderByField') || $filters->get('orderBy')) {
            $field = $filters->get('orderByField') ? $filters->get('orderByField') : 'sequence_number';
            $orderBy = $filters->get('orderBy') ? $filters->get('orderBy') : 'asc';
            $query->whereOrder($field, $orderBy);
        }
    }

    public function setConfig()
    {
        $driver = $this->driver;

        $credentials = collect(json_decode($this['credentials']));

        self::setFilesystem($credentials, $driver);
    }

    public function setAsDefault()
    {
        return $this->set_as_default;
    }

    public static function setFilesystem($credentials, $driver)
    {
        $prefix = env('DYNAMIC_DISK_PREFIX', 'temp_');

        config(['filesystems.default' => $prefix.$driver]);

        $disks = config('filesystems.disks.'.$driver);

        foreach ($disks as $key => $value) {
            if ($credentials->has($key)) {
                $disks[$key] = $credentials[$key];
            }
        }

        if ($driver === 'r2') {
            $disks = self::normaliseR2($disks, $credentials);
        }

        config(['filesystems.disks.'.$prefix.$driver => $disks]);
    }

    /** Cloudflare R2 specifics: region 'auto', path style, private objects, endpoint from account id. */
    protected static function normaliseR2(array $disk, $credentials): array
    {
        $disk['region'] = ! empty($disk['region']) ? $disk['region'] : 'auto';
        $disk['visibility'] = 'private';

        $pathStyle = filter_var($disk['use_path_style_endpoint'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $disk['use_path_style_endpoint'] = $pathStyle === null ? true : $pathStyle;

        if (empty($disk['endpoint']) && ! empty($credentials['account_id'])) {
            $disk['endpoint'] = self::r2EndpointFor($credentials['account_id']);
        }

        foreach (['url', 'root'] as $optional) {
            if (isset($disk[$optional]) && trim((string) $disk[$optional]) === '') {
                $disk[$optional] = null;
            }
        }

        return $disk;
    }

    public static function r2EndpointFor($accountId): ?string
    {
        $accountId = strtolower(trim((string) $accountId));

        return preg_match('/^[a-f0-9]{32}$/', $accountId) ? 'https://'.$accountId.'.r2.cloudflarestorage.com' : null;
    }

    public static function validateCredentials($credentials, $disk)
    {
        return self::checkCredentials($credentials, $disk)['ok'];
    }

    /** Machine code + message of the last failed check (null when it passed). */
    public static function lastCheck(): ?array
    {
        return self::$lastCheck;
    }

    /**
     * Verifies the credentials with a real round trip. S3-compatible drivers (S3, Spaces, R2) talk to
     * the bucket directly so the failure reason (bad key, missing bucket, unreachable endpoint) can be
     * reported; every request is capped at 10 seconds.
     *
     * @return array{ok:bool,error:?string,message:?string}
     */
    public static function checkCredentials($credentials, $disk): array
    {
        $credentials = collect(is_object($credentials) ? (array) $credentials : $credentials);

        if (in_array($disk, ['r2', 'doSpaces'], true) || ($disk === 's3' && $credentials->get('endpoint'))) {
            $endpoint = $credentials->get('endpoint') ?: ($disk === 'r2' ? self::r2EndpointFor($credentials->get('account_id')) : null);

            if (! self::endpointIsSafe((string) $endpoint)) {
                return self::$lastCheck = self::failure('disk_invalid_endpoint', 'The endpoint must be a public https URL.');
            }
        }

        if ($credentials->get('secret') === self::CREDENTIALS_MASK) {
            return self::$lastCheck = self::failure('disk_invalid_access_key', 'Enter the secret access key (the masked value is not a real secret).');
        }

        self::setFilesystem($credentials, $disk);

        $prefix = env('DYNAMIC_DISK_PREFIX', 'temp_');

        if (in_array($disk, self::S3_COMPATIBLE, true)) {
            return self::$lastCheck = self::checkS3Compatible($prefix.$disk);
        }

        $exists = false;

        try {
            $root = '';
            if ($disk == 'dropbox') {
                $root = $credentials['root'].'/';
            }
            Storage::disk($prefix.$disk)->put($root.'crater_temp.text', 'Check Credentials');

            if (Storage::disk($prefix.$disk)->exists($root.'crater_temp.text')) {
                $exists = true;
                Storage::disk($prefix.$disk)->delete($root.'crater_temp.text');
            }
        } catch (\Exception $e) {
            $exists = false;
        }

        return self::$lastCheck = $exists
            ? ['ok' => true, 'error' => null, 'message' => null]
            : self::failure('invalid_credentials', 'Invalid Credentials.');
    }

    protected static function failure(string $code, string $message): array
    {
        return ['ok' => false, 'error' => $code, 'message' => $message];
    }

    protected static function checkS3Compatible(string $diskName): array
    {
        config([
            'filesystems.disks.'.$diskName.'.http' => ['timeout' => 10, 'connect_timeout' => 5],
            'filesystems.disks.'.$diskName.'.retries' => 1,
        ]);
        Storage::forgetDisk($diskName);

        $key = null;
        $client = null;
        $bucket = null;

        try {
            $driver = Storage::disk($diskName)->getDriver();
            $adapter = method_exists($driver, 'getAdapter') ? $driver->getAdapter() : $driver;
            $client = $adapter->getClient();
            $bucket = $adapter->getBucket();
            $key = $adapter->applyPathPrefix('__crater_check/'.bin2hex(random_bytes(6)).'.txt');
            $body = 'Check Credentials';

            // A GET (unlike HEAD) returns the error body, so a bad key / missing bucket is named precisely.
            // Other failures (e.g. no list permission) are left to the write/read check below.
            try {
                $client->listObjectsV2(['Bucket' => $bucket, 'MaxKeys' => 1]);
            } catch (\Aws\Exception\AwsException $e) {
                if (in_array((string) $e->getAwsErrorCode(), ['InvalidAccessKeyId', 'SignatureDoesNotMatch', 'InvalidToken', 'NoSuchBucket'], true)
                    || ! $e->getResponse()) {
                    throw $e;
                }
            }

            $client->putObject(['Bucket' => $bucket, 'Key' => $key, 'Body' => $body]);
            $client->headObject(['Bucket' => $bucket, 'Key' => $key]);
            $read = (string) $client->getObject(['Bucket' => $bucket, 'Key' => $key])['Body'];

            if ($read !== $body) {
                return self::failure('disk_write_failed', 'The bucket accepted the file but returned different content.');
            }

            return ['ok' => true, 'error' => null, 'message' => null];
        } catch (\Aws\Exception\AwsException $e) {
            return self::failureFromAws($e, (string) $bucket);
        } catch (\Throwable $e) {
            return self::failure('disk_endpoint_unreachable', 'Could not reach the storage endpoint: '.$e->getMessage());
        } finally {
            if ($client && $key) {
                try {
                    $client->deleteObject(['Bucket' => $bucket, 'Key' => $key]);
                } catch (\Throwable $e) {
                    // best effort cleanup
                }
            }
        }
    }

    protected static function failureFromAws(\Aws\Exception\AwsException $e, string $bucket): array
    {
        $code = (string) $e->getAwsErrorCode();

        if ($code === '' && $e->getResponse()) {
            $status = $e->getResponse()->getStatusCode();
            $code = in_array($status, [401, 403], true) ? 'AccessDenied' : ($status === 404 ? 'NoSuchBucket' : '');
        }

        if (! $e->getResponse() && $code === '') {
            return self::failure('disk_endpoint_unreachable', 'Could not reach the storage endpoint. Check the endpoint URL and that it is reachable.');
        }

        switch ($code) {
            case 'InvalidAccessKeyId':
            case 'SignatureDoesNotMatch':
            case 'InvalidToken':
            case 'Unauthorized':
                return self::failure('disk_invalid_access_key', 'The access key ID or secret access key is invalid.');
            case 'NoSuchBucket':
            case 'NotFound':
                return self::failure('disk_bucket_not_found', 'Bucket "'.$bucket.'" was not found at this endpoint.');
            case 'AccessDenied':
            case 'Forbidden':
                return self::failure('disk_access_denied', 'The credentials cannot read and write this bucket. Check the bucket name and that the API token has Object Read & Write permission for it.');
        }

        return self::failure('disk_write_failed', 'The storage provider rejected the request ('.($code ?: 'error').').');
    }

    /**
     * SSRF guard for user supplied endpoints: https only, no credentials in the URL, standard port, and
     * the host (and every address it resolves to) must be public.
     */
    public static function endpointIsSafe(string $url, ?callable $resolver = null): bool
    {
        $parts = parse_url($url);

        if (! $parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
            return false;
        }

        return self::hostIsSafe($parts['host'], $resolver);
    }

    public static function hostIsSafe(string $host, ?callable $resolver = null): bool
    {
        $host = strtolower(trim($host, " \t\n\r\0\x0B[]."));

        if ($host === '' || $host === 'localhost' || preg_match('/\.(localhost|local|internal|localdomain|lan|home|corp)$/', $host)) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::ipIsPublic($host);
        }

        $addresses = $resolver ? $resolver($host) : self::resolveHost($host);

        if (empty($addresses)) {
            return false;
        }

        foreach ($addresses as $ip) {
            if (! self::ipIsPublic($ip)) {
                return false;
            }
        }

        return true;
    }

    protected static function resolveHost(string $host): array
    {
        $ips = [];

        foreach ((array) @dns_get_record($host, DNS_A | DNS_AAAA) as $record) {
            $ips[] = $record['ip'] ?? ($record['ipv6'] ?? null);
        }

        if (! array_filter($ips)) {
            $ips = (array) @gethostbynamel($host);
        }

        return array_values(array_filter($ips));
    }

    protected static function ipIsPublic(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        // carrier-grade NAT 100.64.0.0/10 and IPv4-mapped IPv6 are not covered by the PHP flags
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);

            return ! ($long >= ip2long('100.64.0.0') && $long <= ip2long('100.127.255.255'));
        }

        return strpos(strtolower($ip), '::ffff:') !== 0;
    }

    public static function createDisk($request)
    {
        if ($request->set_as_default) {
            self::updateDefaultDisks();
        }

        $disk = self::create([
            'credentials' => $request->credentials,
            'name' => $request->name,
            'driver' => $request->driver,
            'set_as_default' => $request->set_as_default,
            'company_id' => $request->header('company'),
        ]);

        return $disk;
    }

    public static function updateDefaultDisks()
    {
        $disks = self::get();

        foreach ($disks as $disk) {
            $disk->set_as_default = false;
            $disk->save();
        }

        return true;
    }

    public function updateDisk($request)
    {
        $data = [
            'credentials' => $request->credentials,
            'name' => $request->name,
            'driver' => $request->driver,
        ];

        if (! $this->setAsDefault()) {
            // the column is NOT NULL: a request without the flag must mean "not default", never NULL
            $asDefault = filter_var($request->set_as_default, FILTER_VALIDATE_BOOLEAN);

            if ($asDefault) {
                self::updateDefaultDisks();
            }

            $data['set_as_default'] = $asDefault;
        }

        $this->update($data);

        return $this;
    }

    public function setAsDefaultDisk()
    {
        self::updateDefaultDisks();

        $this->set_as_default = true;
        $this->save();

        return $this;
    }

    public function isSystem()
    {
        return $this->type === self::DISK_TYPE_SYSTEM;
    }

    public function isRemote()
    {
        return $this->type === self::DISK_TYPE_REMOTE;
    }
}
