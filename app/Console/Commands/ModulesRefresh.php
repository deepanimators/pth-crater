<?php

namespace Crater\Console\Commands;

use Crater\Support\Modules\EntitlementService;
use Illuminate\Console\Command;

class ModulesRefresh extends Command
{
    protected $signature = 'modules:refresh';

    protected $description = 'Fetch and verify the licence token from the TUC Now marketplace now';

    public function handle(EntitlementService $entitlements)
    {
        $result = $entitlements->refresh(true);

        if ($result['ok']) {
            $this->info($result['changed'] ? 'Licence refreshed (changed).' : 'Licence is up to date.');

            return 0;
        }

        $this->error('Refresh failed: '.$result['error']);

        return 1;
    }
}
