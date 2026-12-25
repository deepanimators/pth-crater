<?php

namespace Crater\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Silber\Bouncer\BouncerFacade;
use Silber\Bouncer\Database\Role;

class RolesEnsureAuditor extends Command
{
    protected $signature = 'roles:ensure-auditor {company? : company id (default: all)}';

    protected $description = 'Create / refresh the read-only "Auditor" role (all view-* abilities, ledger and audit-log read, no write ability)';

    public function handle()
    {
        $ids = $this->argument('company') ? [(int) $this->argument('company')] : DB::table('companies')->pluck('id')->all();

        foreach ($ids as $companyId) {
            BouncerFacade::scope()->to($companyId);

            $role = Role::firstOrCreate(['name' => 'auditor', 'scope' => $companyId], ['title' => 'Auditor']);
            $granted = 0;

            foreach (config('abilities.abilities') as $ability) {
                if ($this->isReadOnly($ability['ability'])) {
                    BouncerFacade::allow($role)->to($ability['ability'], $ability['model']);
                    $granted++;
                } else {
                    BouncerFacade::disallow($role)->to($ability['ability'], $ability['model']);
                }
            }

            BouncerFacade::refresh();
            $this->line("company {$companyId}: role 'auditor' with {$granted} read-only abilities");
        }

        return 0;
    }

    private function isReadOnly(string $ability): bool
    {
        return strpos($ability, 'view-') === 0 || strpos($ability, 'export-') === 0 || $ability === 'dashboard';
    }
}
