<?php

namespace Tests\Unit;

use Aws\Command;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Crater\Generators\AppUrlGenerator;
use Crater\Http\Requests\DiskEnvironmentRequest;
use Crater\Models\FileDisk;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Validator;

/**
 * Cloudflare R2 file disk: SSRF guard, encrypted credentials, masking, config normalisation,
 * request validation and the bucket round trip (AWS SDK mock handler, no network, no database).
 */
class FileDiskR2Test extends TestCase
{
    private const PUBLIC_ENDPOINT = 'https://93.184.216.34'; // IP literal: no DNS lookup in tests

    /** Boots the app without the Pest/dev helpers; phpunit.xml points the database at sqlite memory. */
    public function createApplication()
    {
        $app = require __DIR__.'/../../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    private function credentials(array $override = []): array
    {
        return array_merge([
            'name' => 'R2 files',
            'account_id' => '',
            'endpoint' => self::PUBLIC_ENDPOINT,
            'key' => 'AKIATESTKEY',
            'secret' => 'super-secret-value',
            'bucket' => 'tucbook-files',
            'region' => 'auto',
            'root' => '',
            'url' => '',
            'use_path_style_endpoint' => true,
        ], $override);
    }

    // ------------------------------------------------------------------ SSRF guard

    public function test_endpoint_guard_rejects_unsafe_urls()
    {
        $public = function () {
            return ['93.184.216.34'];
        };

        foreach ([
            'http://abc.r2.cloudflarestorage.com',          // not https
            'https://localhost',
            'https://foo.localhost',
            'https://127.0.0.1',
            'https://10.1.2.3',
            'https://172.16.0.9',
            'https://192.168.1.10',
            'https://169.254.169.254',                      // cloud metadata
            'https://100.64.0.1',                           // carrier-grade NAT
            'https://[::1]',
            'https://user:pass@abc.r2.cloudflarestorage.com',
            'https://abc.r2.cloudflarestorage.com:8443',
            'ftp://abc.r2.cloudflarestorage.com',
            'not a url',
            '',
        ] as $url) {
            $this->assertFalse(FileDisk::endpointIsSafe($url, $public), "should reject {$url}");
        }
    }

    public function test_endpoint_guard_checks_resolved_addresses()
    {
        $url = 'https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com';

        $this->assertTrue(FileDisk::endpointIsSafe($url, function () {
            return ['104.18.0.1', '104.18.1.1'];
        }));

        // a public name that resolves to a private address (DNS rebinding style) is refused
        $this->assertFalse(FileDisk::endpointIsSafe($url, function () {
            return ['104.18.0.1', '10.0.0.7'];
        }));

        $this->assertFalse(FileDisk::endpointIsSafe($url, function () {
            return ['169.254.169.254'];
        }));

        // unresolvable hosts cannot be verified, so they are refused
        $this->assertFalse(FileDisk::endpointIsSafe($url, function () {
            return [];
        }));
    }

    public function test_r2_endpoint_is_built_from_account_id()
    {
        $this->assertSame(
            'https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com',
            FileDisk::r2EndpointFor('0123456789ABCDEF0123456789abcdef')
        );
        $this->assertNull(FileDisk::r2EndpointFor('not-an-id'));
        $this->assertNull(FileDisk::r2EndpointFor(''));
    }

    // ------------------------------------------------------------------ credentials at rest

    public function test_credentials_are_encrypted_at_rest_and_decrypt_transparently()
    {
        $disk = new FileDisk(['credentials' => $this->credentials()]);

        $stored = $disk->getAttributes()['credentials'];
        $this->assertStringNotContainsString('super-secret-value', $stored);
        $this->assertStringNotContainsString('AKIATESTKEY', $stored);
        $this->assertArrayHasKey('__enc', json_decode($stored, true));

        $this->assertSame('super-secret-value', json_decode($disk->credentials, true)['secret']);
        $this->assertSame('tucbook-files', $disk->credentialsArray()['bucket']);
    }

    public function test_legacy_plain_json_credentials_still_work()
    {
        $disk = new FileDisk();
        $disk->setRawAttributes(['credentials' => '{"key":"legacy","secret":"plain","bucket":"b"}']);

        $this->assertSame('legacy', $disk->credentialsArray()['key']);
        $this->assertSame('plain', $disk->credentialsArray()['secret']);
    }

    public function test_undecryptable_credentials_fail_closed()
    {
        $disk = new FileDisk();
        $disk->setRawAttributes(['credentials' => json_encode(['__enc' => 'garbage-payload'])]);

        $this->assertSame([], $disk->credentialsArray());
    }

    public function test_api_output_masks_secrets_and_update_keeps_them()
    {
        $disk = new FileDisk(['credentials' => $this->credentials(['token' => 'dropbox-token'])]);

        $masked = json_decode($disk->maskedCredentials(), true);
        $this->assertSame(FileDisk::CREDENTIALS_MASK, $masked['secret']);
        $this->assertSame(FileDisk::CREDENTIALS_MASK, $masked['token']);
        $this->assertSame('tucbook-files', $masked['bucket']);
        $this->assertStringNotContainsString('super-secret-value', $disk->maskedCredentials());

        // the browser sends the mask back for an untouched secret: the stored one is kept
        $merged = $disk->mergeMaskedCredentials(array_merge($masked, ['bucket' => 'other-bucket']));
        $this->assertSame('super-secret-value', $merged['secret']);
        $this->assertSame('dropbox-token', $merged['token']);
        $this->assertSame('other-bucket', $merged['bucket']);

        // a newly typed secret replaces it
        $merged = $disk->mergeMaskedCredentials(array_merge($masked, ['secret' => 'new-secret']));
        $this->assertSame('new-secret', $merged['secret']);
    }

    // ------------------------------------------------------------------ disk configuration

    public function test_r2_disk_config_is_normalised()
    {
        FileDisk::setFilesystem(collect($this->credentials(['region' => '', 'use_path_style_endpoint' => 'false'])), 'r2');

        $disk = config('filesystems.disks.temp_r2');

        $this->assertSame('s3', $disk['driver']);
        $this->assertSame('auto', $disk['region']);
        $this->assertSame('private', $disk['visibility']);
        $this->assertFalse($disk['use_path_style_endpoint']);
        $this->assertSame('tucbook-files', $disk['bucket']);
        $this->assertSame('AKIATESTKEY', $disk['key']);
        $this->assertNull($disk['root']);
        $this->assertNull($disk['url']);
        $this->assertSame('temp_r2', config('filesystems.default'));
    }

    public function test_r2_disk_config_uses_account_id_when_endpoint_is_empty()
    {
        FileDisk::setFilesystem(collect($this->credentials([
            'endpoint' => '',
            'account_id' => '0123456789abcdef0123456789abcdef',
        ])), 'r2');

        $this->assertSame(
            'https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com',
            config('filesystems.disks.temp_r2.endpoint')
        );
        $this->assertTrue(config('filesystems.disks.temp_r2.use_path_style_endpoint'));
    }

    public function test_private_remote_disks_are_served_by_the_app_route()
    {
        config(['filesystems.disks.r2.url' => null, 'filesystems.disks.public_r2' => [
            'driver' => 's3', 'url' => 'https://files.example.com',
        ]]);

        $this->assertTrue(AppUrlGenerator::servedByApp('r2'));
        $this->assertFalse(AppUrlGenerator::servedByApp('public_r2'));
        $this->assertFalse(AppUrlGenerator::servedByApp('local'));
    }

    // ------------------------------------------------------------------ request validation

    public function test_request_validation_for_r2()
    {
        $rules = function (array $credentials) {
            $request = new DiskEnvironmentRequest();
            $request->replace(['name' => 'R2', 'driver' => 'r2', 'credentials' => $credentials]);

            return Validator::make($request->all(), $request->rules());
        };

        $this->assertTrue($rules($this->credentials())->passes());
        $this->assertTrue($rules($this->credentials(['endpoint' => '', 'account_id' => '0123456789abcdef0123456789abcdef']))->passes());

        $this->assertTrue($rules($this->credentials(['endpoint' => 'http://93.184.216.34']))->fails());
        $this->assertTrue($rules($this->credentials(['endpoint' => 'https://127.0.0.1']))->fails());
        $this->assertTrue($rules($this->credentials(['endpoint' => 'https://169.254.169.254']))->fails());
        $this->assertTrue($rules($this->credentials(['endpoint' => '', 'account_id' => '']))->fails());
        $this->assertTrue($rules($this->credentials(['account_id' => 'short']))->fails());
        $this->assertTrue($rules($this->credentials(['bucket' => 'Bad_Bucket']))->fails());
        $this->assertTrue($rules($this->credentials(['key' => '']))->fails());
        $this->assertTrue($rules($this->credentials(['secret' => '']))->fails());
        $this->assertTrue($rules($this->credentials(['root' => '../etc']))->fails());
        $this->assertTrue($rules($this->credentials(['url' => 'http://files.example.com']))->fails());
        $this->assertTrue($rules($this->credentials(['url' => 'https://files.example.com']))->passes());

        $unknown = new DiskEnvironmentRequest();
        $unknown->replace(['name' => 'x', 'driver' => 'ftp']);
        $this->assertTrue(Validator::make($unknown->all(), $unknown->rules())->fails());
    }

    // ------------------------------------------------------------------ bucket round trip

    private function mockS3(array $queue): MockHandler
    {
        $handler = new MockHandler($queue);
        config(['filesystems.disks.r2.handler' => $handler]);

        return $handler;
    }

    private function awsError(string $code, int $status): AwsException
    {
        return new AwsException($code, new Command('ListObjectsV2'), [
            'code' => $code,
            'response' => new Response($status),
        ]);
    }

    public function test_round_trip_succeeds_and_cleans_up()
    {
        $handler = $this->mockS3([
            new Result([]),                                              // ListObjectsV2
            new Result([]),                                              // PutObject
            new Result([]),                                              // HeadObject
            new Result(['Body' => \GuzzleHttp\Psr7\Utils::streamFor('Check Credentials')]), // GetObject
            new Result([]),                                              // DeleteObject
        ]);

        $result = FileDisk::checkCredentials($this->credentials(), 'r2');

        $this->assertTrue($result['ok'], (string) $result['message']);
        $this->assertCount(0, $handler, 'every S3 call (including the delete) must have been made');
    }

    public function test_round_trip_reports_a_bad_access_key()
    {
        $this->mockS3([$this->awsError('InvalidAccessKeyId', 403), new Result([])]);

        $result = FileDisk::checkCredentials($this->credentials(), 'r2');

        $this->assertFalse($result['ok']);
        $this->assertSame('disk_invalid_access_key', $result['error']);
        $this->assertSame($result, FileDisk::lastCheck());
    }

    public function test_round_trip_reports_a_missing_bucket()
    {
        $this->mockS3([$this->awsError('NoSuchBucket', 404)]);

        $result = FileDisk::checkCredentials($this->credentials(), 'r2');

        $this->assertSame('disk_bucket_not_found', $result['error']);
        $this->assertStringContainsString('tucbook-files', $result['message']);
    }

    public function test_round_trip_reports_missing_permissions()
    {
        $this->mockS3([new Result([]), $this->awsError('AccessDenied', 403), new Result([])]);

        $this->assertSame('disk_access_denied', FileDisk::checkCredentials($this->credentials(), 'r2')['error']);
    }

    public function test_round_trip_reports_an_unreachable_endpoint()
    {
        $this->mockS3([
            new AwsException('cURL error 6: Could not resolve host', new Command('ListObjectsV2')),
        ]);

        $this->assertSame('disk_endpoint_unreachable', FileDisk::checkCredentials($this->credentials(), 'r2')['error']);
    }

    public function test_unsafe_endpoint_is_refused_before_any_request()
    {
        $handler = $this->mockS3([new Result([])]);

        $result = FileDisk::checkCredentials($this->credentials(['endpoint' => 'https://169.254.169.254']), 'r2');

        $this->assertSame('disk_invalid_endpoint', $result['error']);
        $this->assertCount(1, $handler, 'no request may be sent to an unsafe endpoint');
    }

    public function test_masked_secret_is_never_accepted_as_a_real_secret()
    {
        $handler = $this->mockS3([new Result([])]);

        $result = FileDisk::checkCredentials($this->credentials(['secret' => FileDisk::CREDENTIALS_MASK]), 'r2');

        $this->assertSame('disk_invalid_access_key', $result['error']);
        $this->assertCount(1, $handler);
    }
}
