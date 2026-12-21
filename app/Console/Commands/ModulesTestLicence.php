<?php

namespace Crater\Console\Commands;

use Crater\Models\Company;
use Crater\Support\Modules\EntitlementService;
use Crater\Support\Modules\LicenceException;
use Crater\Support\Modules\LicenseVerifier;
use Crater\Support\Modules\TestKeys;
use Crater\Support\Modules\TestLicenceMinter;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Mints a licence signed with the THROWAWAY test key so module enabling can be tested without the real
 * marketplace. Dry-run by default. See docs/modules/07-testing-modules-locally.md.
 */
class ModulesTestLicence extends Command
{
    protected $signature = 'modules:test-licence
        {--company=* : Company ids the licence covers (default: all companies)}
        {--modules=all : Comma separated module slugs, or "all"}
        {--days=30 : Days until the licence expires}
        {--plan=pro : Plan name}
        {--status=active : active|trial|grace|expired|suspended}
        {--grace-days=14 : Grace window after expiry}
        {--store : Save the licence (and a dummy install token) on this installation}
        {--revoke : Revoke and remove the stored licence}
        {--show : Print the full token}
        {--allow-remote-db : Allow writing to a non-local database}
        {--force-production : Allow writing when APP_ENV=production (needs --i-know)}
        {--i-know : Confirms you understand this writes to the database}';

    protected $description = 'Mint a TEST licence (throwaway key) for module testing; dry-run unless --store/--revoke';

    public function handle(EntitlementService $entitlements)
    {
        if (! config('marketplace.test_keys_enabled')) {
            $this->error('Test licences are disabled. Set MARKETPLACE_TEST_MODE=true (and, in production, also MARKETPLACE_ALLOW_TEST_KEYS_IN_PRODUCTION=true).');

            return 1;
        }

        $kid = TestKeys::KID;
        if (! isset(config('marketplace.keys')[$kid])) {
            $this->error("The test public key '{$kid}' is not configured (MARKETPLACE_PUBLIC_KEYS).");

            return 1;
        }

        $write = $this->option('store') || $this->option('revoke');

        if ($write && ($reason = $this->writeRefusal())) {
            $this->error($reason);

            return 1;
        }

        $settings = $entitlements->settings();

        if ($this->option('revoke')) {
            return $this->revoke($entitlements);
        }

        $status = (string) $this->option('status');
        if (! in_array($status, TestLicenceMinter::STATUSES, true)) {
            $this->error('--status must be one of '.implode('|', TestLicenceMinter::STATUSES));

            return 1;
        }

        $key = TestKeys::privateKey();
        if (! $key) {
            $this->error('Private test key not found. Set MARKETPLACE_TEST_PRIVATE_KEY_PATH (or MARKETPLACE_TEST_PRIVATE_KEY as base64).');

            return 1;
        }

        $all = array_keys($entitlements->registry()->all());
        $modules = $this->option('modules') === 'all'
            ? $all
            : array_values(array_filter(array_map('trim', explode(',', strtolower($this->option('modules'))))));

        if ($unknown = array_diff($modules, $all)) {
            $this->error('Unknown module(s): '.implode(', ', $unknown).'. Bundled: '.implode(', ', $all));

            return 1;
        }

        $installationId = $write ? $settings->ensureInstallationId() : ($settings->installationId() ?: '00000000-0000-4000-8000-000000000000');

        $companyIds = array_values(array_filter(array_map('intval', (array) $this->option('company'))));
        $handles = array_map(function ($id) use ($entitlements, $installationId) {
            return 'c_'.substr(hash('sha256', $installationId.':'.$id), 0, 8);
        }, $companyIds);

        [$jwt, $claims] = TestLicenceMinter::mint([
            'installation_id' => $installationId,
            'modules' => $modules,
            'companies' => $handles,
            'status' => $status,
            'days' => (int) $this->option('days'),
            'plan' => (string) $this->option('plan'),
            'grace_days' => (int) $this->option('grace-days'),
            'ver' => max(time(), $settings->licenseVersion() + 1),
            'issuer' => config('marketplace.issuer'),
            'audience' => config('marketplace.audience'),
            'kid' => $kid,
            'key' => $key,
        ]);

        $this->table(['Item', 'Value'], [
            ['installation id', $installationId.($write ? '' : ($settings->installationId() ? '' : ' (placeholder: none stored yet)'))],
            ['modules', implode(', ', $modules)],
            ['companies', $companyIds ? implode(', ', $companyIds).' ('.implode(', ', $handles).')' : '* (all)'],
            ['status / plan', $status.' / '.$this->option('plan')],
            ['expires', date('c', $claims['exp']).' (grace '.$claims['grace_days'].' d)'],
            ['kid / ver / jti', $kid.' / '.$claims['ver'].' / '.$claims['jti']],
            ['token', $this->option('show') ? $jwt : substr($jwt, 0, 24).'… ('.strlen($jwt).' chars)'],
        ]);

        // Self-check: the platform's verifier must accept what we just minted.
        try {
            $verified = app(LicenseVerifier::class)->verify($jwt, $installationId);
            $verified['_kid'] = $kid;
        } catch (LicenceException $e) {
            $this->error('Self-check failed: the minted licence does not verify ('.$e->reason.').');

            return 1;
        }

        if (! $write) {
            $this->warn('Dry run only. Add --store to save it'.(app()->environment('production') ? ' (production needs --force-production --i-know --allow-remote-db).' : '.'));

            return 0;
        }

        if (! $settings->installToken()) {
            $settings->setInstallToken((string) (env('MARKETPLACE_TEST_INSTALL_TOKEN') ?: 'tnk_test_'.Str::lower(Str::random(40))));
            $settings->set('marketplace_registered_at', now()->toIso8601String());
        }

        $entitlements->acceptToken($jwt, $verified);

        $this->info('Stored. Modules are now licensed for '.($companyIds ? 'company '.implode(', ', $companyIds) : 'all companies').' (owners still enable them per company in Settings → Modules).');

        return 0;
    }

    protected function revoke(EntitlementService $entitlements)
    {
        $settings = $entitlements->settings();
        $token = $settings->licenseToken();

        if (! $token) {
            $this->info('No stored licence to revoke.');

            return 0;
        }

        $parts = explode('.', $token);
        $claims = json_decode((string) LicenseVerifier::b64uDecode($parts[1] ?? ''), true);

        if (! empty($claims['jti'])) {
            $settings->addRevokedJti([$claims['jti']]);
        }

        $settings->forget('marketplace_license_token');
        $settings->forget('marketplace_license_ver');
        $entitlements->forgetMemo();

        $this->info('Stored licence revoked and removed'.(! empty($claims['jti']) ? ' ('.$claims['jti'].').' : '.'));

        return 0;
    }

    /** Why writing is refused (null = allowed). */
    protected function writeRefusal(): ?string
    {
        $production = app()->environment('production');

        if ($production && ! ($this->option('force-production') && $this->option('i-know'))) {
            return 'APP_ENV=production: refusing to write. (Only with --force-production --i-know --allow-remote-db, against a database you mean to change.)';
        }

        $config = config('database.connections.'.config('database.default'));
        $host = (string) ($config['host'] ?? '');
        $local = ($config['driver'] ?? '') === 'sqlite' || in_array($host, ['', 'localhost', '127.0.0.1', '::1', 'host.docker.internal'], true);

        if (! $local && ! $this->option('allow-remote-db')) {
            return "The database host is remote ({$host}) — this might be production. Use a local database / Neon TEST branch, or pass --allow-remote-db if you really mean it.";
        }

        return null;
    }
}
