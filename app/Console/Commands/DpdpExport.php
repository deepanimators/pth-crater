<?php

namespace Crater\Console\Commands;

use Crater\Services\Audit\AuditService;
use Crater\Services\Privacy\TenantExporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DpdpExport extends Command
{
    protected $signature = 'dpdp:export {company : company id} {--customer= : export only this customer (data-principal access request)} {--out= : output directory} {--max-part-bytes=4000000 : raw bytes per ZIP part (keep below ~4.4 MB for hosting limits)}';

    protected $description = 'DPDP: export a tenant (or one customer) as ZIP parts of NDJSON, batched, secrets excluded';

    public function handle()
    {
        $companyId = (int) $this->argument('company');
        if (! DB::table('companies')->where('id', $companyId)->exists()) {
            $this->error('company not found');

            return 1;
        }

        $customer = $this->option('customer') !== null ? (int) $this->option('customer') : null;
        $cap = max(100000, min(4300000, (int) $this->option('max-part-bytes')));
        $out = $this->option('out') ?: storage_path('app/dpdp-export-'.$companyId.'-'.date('Ymd-His'));

        $manifest = (new TenantExporter($companyId, $out, $cap))->export($customer);

        foreach ($manifest['parts'] as $p) {
            $this->line(sprintf('%s  %d bytes', $p['file'], $p['bytes']));
        }
        $this->info('Rows: '.json_encode($manifest['row_counts']));
        $this->info('Written to '.$out.'. Deliver through a private channel; never upload to a public bucket.');

        if (Schema::hasTable('privacy_requests')) {
            DB::table('privacy_requests')->insert([
                'company_id' => $companyId, 'subject_type' => $customer === null ? 'tenant' : 'customer', 'subject_id' => $customer,
                'type' => 'EXPORT', 'status' => 'completed', 'summary' => json_encode(['parts' => count($manifest['parts'])]),
                'requested_at' => now(), 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        try {
            AuditService::event('exported', $companyId, 'Tenant', $customer, 'DPDP data export', null, ['scope' => $manifest['scope']], ['dpdp_export']);
        } catch (\Throwable $e) {
        }

        return 0;
    }
}
