<?php

namespace Crater\Console\Commands;

use Crater\Services\Account\AccountDeletionService;
use Illuminate\Console\Command;

class AccountProcessDeletions extends Command
{
    protected $signature = 'account:process-deletions';

    protected $description = 'Erase accounts whose deletion request grace period (ACCOUNT_DELETION_GRACE_DAYS) has ended.';

    public function handle(AccountDeletionService $service)
    {
        $n = $service->processDue();
        $this->info($n.' account(s) processed.');

        return 0;
    }
}
