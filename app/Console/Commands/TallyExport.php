<?php

namespace Crater\Console\Commands;

use Crater\Models\Company;
use Crater\Services\Tally\TallyExporter;
use Illuminate\Console\Command;

class TallyExport extends Command
{
    protected $signature = 'tally:export {company : company id} {--from= : Y-m-d} {--to= : Y-m-d} {--out= : output directory} {--tally-company= : company name inside Tally}';

    protected $description = 'Write Tally XML: masters.xml then vouchers-NN.xml parts (each below ~4 MB). Import masters first.';

    public function handle()
    {
        $company = Company::findOrFail((int) $this->argument('company'));
        $from = $this->option('from') ?: date('Y-04-01');
        $to = $this->option('to') ?: date('Y-m-d');
        $out = rtrim($this->option('out') ?: storage_path('app/tally-'.$company->id), '/');
        $tally = $this->option('tally-company') ?: $company->name;

        if (! is_dir($out) && ! mkdir($out, 0750, true)) {
            $this->error('cannot create '.$out);

            return 1;
        }

        $exporter = new TallyExporter($company->id);
        file_put_contents($out.'/masters.xml', $exporter->masters($tally, $from, $to));
        $this->line('masters.xml');

        $after = 0;
        $part = 1;
        do {
            $r = $exporter->vouchers($tally, $from, $to, $after);
            $file = sprintf('%s/vouchers-%02d.xml', $out, $part);
            file_put_contents($file, $r['xml']);
            $this->line(basename($file).' ('.$r['count'].' vouchers)');
            foreach ($r['skipped'] as $s) {
                $this->warn('skipped journal entry '.$s['entry_id'].': '.$s['reason']);
            }
            $after = $r['next_after_id'];
            $part++;
        } while ($r['truncated'] && $after !== null);

        $this->info('Done. Import masters.xml first, then the vouchers files, in Tally (Import Data). Check Tally\'s import log: it fails silently on unknown ledgers.');

        return 0;
    }
}
