<?php

namespace Crater\Console\Commands;

use Crater\Models\Company;
use Crater\Support\Modules\EntitlementService;
use Illuminate\Console\Command;

class ModulesStatus extends Command
{
    protected $signature = 'modules:status {--company= : Company id (default: every company)}';

    protected $description = 'List bundled modules, their licence state per company and the marketplace connection';

    public function handle(EntitlementService $entitlements)
    {
        $registry = $entitlements->registry();

        $this->info('Bundled modules (Modules/*/module.json): '.count($registry->all()));

        foreach ($registry->errors() as $error) {
            $this->warn('  skipped '.$error['path'].' → '.$error['error']);
        }

        $summary = $entitlements->summary();
        $this->line('Marketplace: '.$summary['marketplace_url'].' — '.($summary['connected'] ? 'connected' : 'NOT connected'));
        foreach (['installation_id', 'licence_phase', 'licence_expires_at', 'grace_until', 'last_ok_at', 'last_error'] as $key) {
            if (! empty($summary[$key])) {
                $this->line("  {$key}: {$summary[$key]}");
            }
        }
        if (! $summary['keys_configured']) {
            $this->warn('  No signing public key configured (MARKETPLACE_PUBLIC_KEY / config/marketplace.php): marketplace licences cannot verify.');
        }
        $this->line('Grandfathered companies: '.implode(',', config('marketplace.grandfathered_company_ids')));
        $this->newLine();

        $companies = $this->option('company') ? Company::whereKey($this->option('company'))->get() : Company::orderBy('id')->get();

        foreach ($companies as $company) {
            $this->line("Company #{$company->id} {$company->name}");
            $rows = [];
            foreach ($registry->all() as $slug => $m) {
                $s = $entitlements->state($slug, (int) $company->id);
                $rows[] = [$slug, $m['version'], $s['status'], $s['reason'] ?: '-', $s['source'] ?: '-', $s['enabled'] ? 'yes' : 'no', $s['allowed'] ? ($s['writable'] ? 'rw' : 'ro') : '-', $s['expires_at'] ?: '-'];
            }
            $this->table(['module', 'ver', 'status', 'reason', 'source', 'enabled', 'access', 'expires'], $rows);
        }

        return 0;
    }
}
