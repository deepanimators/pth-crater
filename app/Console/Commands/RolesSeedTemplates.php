<?php

namespace Crater\Console\Commands;

use Crater\Support\Rbac\RoleTemplates;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RolesSeedTemplates extends Command
{
    protected $signature = 'roles:seed-templates {company? : company id (default: all)} {--refresh : re-grant template abilities to roles that already exist (never revokes)}';

    protected $description = 'Create the Owner/Admin/Accountant/Viewer/Auditor/Sales role templates (config/rbac.php) per company, additively';

    public function handle()
    {
        $ids = $this->argument('company') ? [(int) $this->argument('company')] : DB::table('companies')->pluck('id')->all();

        foreach ($ids as $companyId) {
            $result = RoleTemplates::seed((int) $companyId, (bool) $this->option('refresh'));
            $this->line('company '.$companyId.': '.json_encode($result));
        }

        return 0;
    }
}
