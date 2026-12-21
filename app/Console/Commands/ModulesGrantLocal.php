<?php

namespace Crater\Console\Commands;

use Crater\Models\LicenceEvent;
use Crater\Models\ModuleLicense;
use Crater\Support\Modules\EntitlementService;
use Illuminate\Console\Command;

/**
 * Ops/dev helper: grant a bundled module locally without the marketplace (air-gapped installs, demos,
 * development). Honoured only when MODULES_ALLOW_LOCAL_GRANTS=true, so a DB edit alone cannot unlock a
 * module in production.
 */
class ModulesGrantLocal extends Command
{
    protected $signature = 'modules:grant-local {slug} {--days= : Expire after N days (default: never)} {--revoke : Remove the local grant} {--force : Allow in production}';

    protected $description = 'Grant (or revoke) a bundled module locally (source=manual)';

    public function handle(EntitlementService $entitlements)
    {
        $slug = strtolower($this->argument('slug'));

        if (! $entitlements->registry()->has($slug)) {
            $this->error("Unknown module '{$slug}'.");

            return 1;
        }

        if (app()->environment('production') && ! $this->option('force')) {
            $this->error('Refusing in production without --force.');

            return 1;
        }

        if ($this->option('revoke')) {
            ModuleLicense::where('slug', $slug)->where('source', 'manual')->delete();
            LicenceEvent::record('local_grant_revoked', $slug);
            $this->info("Local grant for '{$slug}' removed.");

            return 0;
        }

        ModuleLicense::updateOrCreate(['slug' => $slug], [
            'status' => 'active',
            'plan' => 'local',
            'source' => 'manual',
            'scope' => 'company',
            'limits' => [],
            'company_handles' => ['*'],
            'starts_at' => now(),
            'expires_at' => $this->option('days') ? now()->addDays((int) $this->option('days')) : null,
            'verified_at' => now(),
            'last_checked_at' => now(),
        ]);

        LicenceEvent::record('local_grant', $slug, ['days' => $this->option('days')]);
        $this->info("Granted '{$slug}' locally. It takes effect only while MODULES_ALLOW_LOCAL_GRANTS=true"
            .(config('marketplace.allow_local_grants') ? ' (currently ON).' : ' (currently OFF — set it to true).'));
        $this->line('Companies still need to enable the module (Settings → Modules).');

        return 0;
    }
}
