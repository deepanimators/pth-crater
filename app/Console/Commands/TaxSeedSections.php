<?php

namespace Crater\Console\Commands;

use Crater\Services\Tax\TaxDeductionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class TaxSeedSections extends Command
{
    protected $signature = 'tax:seed-sections {company? : company id (default: all companies)}';

    protected $description = 'Copy TDS/TCS section rates from config/tax_india.php into the company tables (never overwrites existing rows)';

    public function handle(TaxDeductionService $service)
    {
        $ids = $this->argument('company') ? [(int) $this->argument('company')] : DB::table('companies')->pluck('id')->all();

        foreach ($ids as $id) {
            $r = $service->seedCompany((int) $id);
            $this->line("company {$id}: +{$r['tds']} TDS, +{$r['tcs']} TCS sections");
        }

        return 0;
    }
}
