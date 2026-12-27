<?php

namespace Crater\Console\Commands;

use Crater\Services\Push\PushNotifier;
use Illuminate\Console\Command;

class PushProcessReceipts extends Command
{
    protected $signature = 'push:receipts';

    protected $description = 'Read Expo push receipts (>= 15 minutes old) and drop device tokens Expo reports as unregistered.';

    public function handle(PushNotifier $push)
    {
        $r = $push->processReceipts();
        $this->info($r['checked'].' receipt(s) checked, '.$r['removed'].' token(s) removed.');

        return 0;
    }
}
