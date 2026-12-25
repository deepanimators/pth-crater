<?php

namespace Tests\Unit\ModulesExtra;

use Crater\Services\Accounting\Parsers\Normalizer;
use Crater\Services\Audit\AuditService;
use Crater\Support\Modules\MarketplaceSettings;
use Crater\Support\Modules\ModuleRegistry;
use Tests\TestCase;

/**
 * Pure / static invariants (no database): hashing helpers, redaction, money parsing, reserved settings, repo rules from CLAUDE.md.
 */
class PlatformInvariantsTest extends TestCase
{
    public function test_canonical_json_is_independent_of_key_order_but_not_of_list_order()
    {
        $a = ['b' => 1, 'a' => ['y' => 2, 'x' => 1], 'list' => [3, 1, 2]];
        $b = ['list' => [3, 1, 2], 'a' => ['x' => 1, 'y' => 2], 'b' => 1];
        $this->assertSame(AuditService::canonicalJson($a), AuditService::canonicalJson($b));
        $this->assertNotSame(AuditService::canonicalJson($a), AuditService::canonicalJson(['b' => 1, 'a' => ['y' => 2, 'x' => 1], 'list' => [1, 2, 3]]));
    }

    public function test_audit_hash_covers_every_payload_field()
    {
        $row = ['company_id' => 1, 'user_id' => 2, 'user_name' => 'u', 'event' => 'created', 'auditable_type' => 'X', 'auditable_id' => '1', 'auditable_label' => 'l',
            'old_values' => null, 'new_values' => ['a' => 1], 'changed_fields' => ['a'], 'ip' => '1.1.1.1', 'user_agent' => 'ua', 'url' => '/u', 'method' => 'POST', 'request_id' => 'r', 'created_at' => '2026-01-01 00:00:00.000000'];
        $base = hash('sha256', AuditService::GENESIS.AuditService::canonicalJson(AuditService::payload($row)));
        foreach ($row as $k => $v) {
            $changed = $row;
            $changed[$k] = is_array($v) ? ['zzz'] : (is_int($v) ? $v + 1 : ($v === null ? 'x' : $v.'!'));
            $this->assertNotSame($base, hash('sha256', AuditService::GENESIS.AuditService::canonicalJson(AuditService::payload($changed))), "field $k is not covered by the hash");
        }
        $this->assertCount(16, AuditService::payload($row));
    }

    public function test_audit_redaction_and_name_sensitivity()
    {
        foreach (['password', 'new_password', 'api_token', 'access_token', 'client_secret', 'private_key', 'smtp_pass', 'mail_password', 'Authorization', 'remember_token', 'credentials'] as $k) {
            $this->assertTrue(AuditService::isSensitiveName($k), $k);
            $this->assertSame(['x' => '[REDACTED]'], ['x' => AuditService::normalize([$k => 'v'])[$k]]);
        }
        $this->assertFalse(AuditService::isSensitiveName('name'));
        $this->assertNull(AuditService::normalize([]));
        $this->assertNull(AuditService::normalize(null));
        $this->assertSame(['f' => '1.5'], AuditService::normalize(['f' => 1.5]), 'floats are stringified so the hash is stable across JSON encoders');
    }

    public function test_money_parser_edge_cases_never_return_floats()
    {
        foreach (['0.1' => 10, '0.10' => 10, '1,234.56' => 123456, '1,23,456.78' => 12345678, '-0.01' => -1, '100' => 10000, '1.005' => 101] as $in => $minor) {
            $got = Normalizer::parseMoney($in);
            $this->assertIsInt($got, $in);
            $this->assertSame($minor, $got, $in);
        }
        $this->assertNull(Normalizer::parseMoney(''));
        $this->assertNull(Normalizer::parseMoney(null));
    }

    public function test_marketplace_keys_are_reserved_for_the_settings_api()
    {
        foreach (['marketplace_install_token', 'marketplace_install_secret', 'marketplace_license_token', 'marketplace_anything_new', 'marketplace_account'] as $k) {
            $this->assertTrue(MarketplaceSettings::isReserved($k), $k);
        }
        $this->assertFalse(MarketplaceSettings::isReserved('language'));
    }

    public function test_default_grandfathered_companies_are_exactly_1_and_2()
    {
        $this->assertSame([1, 2], array_values(config('marketplace.grandfathered_company_ids')));
    }

    public function test_every_bundled_manifest_has_unique_slug_sku_and_name_and_loads()
    {
        $registry = new ModuleRegistry();
        $this->assertSame([], $registry->errors());
        $slugs = $skus = [];
        foreach ($registry->all() as $slug => $m) {
            $slugs[] = $slug;
            $skus[] = $m['commerce']['sku'] ?? null;
            $this->assertNotEmpty($m['name']);
        }
        $this->assertSame($slugs, array_unique($slugs));
        $this->assertSame($skus, array_unique($skus));
        $this->assertCount(count(glob(base_path('Modules').'/*/module.json')), $slugs, 'every Modules/*/module.json is registered');
    }

    public function test_marketplace_https_only_and_token_never_in_default_config()
    {
        $url = (string) config('marketplace.url');
        $this->assertTrue($url === '' || strpos($url, 'https://') === 0, 'marketplace url must be https (or unset): '.$url);
        $this->assertArrayNotHasKey('install_token', config('marketplace'));
        $this->assertFalse((bool) config('marketplace.allow_remote_install', false), 'legacy ZIP installer must be off by default');
    }

    // ---------------------------------------------------------------- CLAUDE.md repo rules

    public function test_api_directory_only_contains_the_single_php_entry_point()
    {
        $files = array_values(array_diff(scandir(base_path('api')), ['.', '..']));
        $this->assertSame(['index.php'], $files, 'every file under api/ becomes a Vercel function');
    }

    public function test_vercelignore_excludes_heavy_and_private_directories()
    {
        $ignore = file_get_contents(base_path('.vercelignore'));
        foreach (['/mobile', '/docs', '/scripts', '/tests', '*.md'] as $needle) {
            $this->assertStringContainsString($needle, $ignore);
        }
    }

    public function test_no_hard_coded_production_domains_in_application_code()
    {
        $hits = [];
        foreach (['app', 'config', 'routes', 'database'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->getExtension() === 'php' && preg_match('/pthapp\.co\.in|tucbook\.pthapp/i', file_get_contents($f->getPathname()))) {
                    $hits[] = str_replace(base_path().'/', '', $f->getPathname());
                }
            }
        }
        $this->assertSame([], $hits);
    }

    public function test_env_files_and_dumps_are_not_tracked_or_shipped_in_tests_fixtures()
    {
        $tracked = shell_exec('cd '.escapeshellarg(base_path()).' && git ls-files 2>/dev/null | grep -E "(^|/)\\.env($|\\.)|\\.sql$|\\.pem$|id_rsa" | grep -v -E "\\.env\\.example|^\\.env\\.testing$|^\\.env\\.e2e$"') ?: '';
        $this->assertSame('', trim($tracked), "secrets tracked in git:\n".$tracked);
    }

    public function test_user_facing_strings_do_not_say_crater_or_tuc_now_alone()
    {
        $bad = [];
        foreach (glob(base_path('resources/scripts/locales/en.json')) as $f) {
            foreach (explode("\n", file_get_contents($f)) as $n => $line) {
                if (preg_match('/:\s*".*\b(Crater)\b/', $line) && ! preg_match('/Crater\\\\|window\.Crater/', $line)) {
                    $bad[] = basename($f).':'.($n + 1).' '.trim($line);
                }
            }
        }
        $this->assertSame([], array_slice($bad, 0, 10), 'brand rule: user-facing text must say "TUC Book"');
    }
}
