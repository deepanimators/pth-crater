<?php

namespace Crater\Console\Commands;

use Crater\Services\Privacy\CustomerEraser;
use Illuminate\Console\Command;

class DpdpEraseCustomer extends Command
{
    protected $signature = 'dpdp:erase-customer {company : company id} {customer : customer id} {--force : actually anonymise (default is a dry run)} {--drop-gstin : also clear the GSTIN} {--reason= : request reference / reason}';

    protected $description = 'DPDP erasure: anonymise a customer\'s personal data while keeping the accounting records (dry run unless --force)';

    public function handle(CustomerEraser $eraser)
    {
        try {
            $r = $eraser->run((int) $this->argument('company'), (int) $this->argument('customer'), (bool) $this->option('force'), (bool) $this->option('drop-gstin'), (string) $this->option('reason'));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $this->line('Customer: '.$r['customer']['id'].' "'.$r['customer']['name_before'].'"'.($r['customer']['already_anonymised'] ? ' (already anonymised)' : ''));
        foreach ($r['actions'] as $k => $v) {
            $this->line(sprintf('  %-32s %d', $k, $v));
        }

        $this->info($r['executed'] ? 'Anonymised.' : 'Dry run only - nothing changed. Re-run with --force after a database backup.');

        return 0;
    }
}
