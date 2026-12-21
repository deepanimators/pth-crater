<?php

namespace Crater\Services\Privacy;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ZipArchive;

/**
 * B8 DPDP: portable export of one tenant's data (or one customer's data) as ZIP parts of NDJSON files.
 * Every part stays below ~4.4 MB (raw cap 4,000,000 bytes, deflated) so each can be served inside the Vercel 4.5 MB
 * response limit; rows are read in batches so memory stays flat. Secrets (password hashes, tokens, gateway/SMTP
 * credentials) are never exported.
 */
class TenantExporter
{
    /** table => customer-scope filter (null = not part of a customer export) */
    private const TABLES = [
        'customers' => 'id',
        'customer_contacts' => 'customer_id',
        'addresses' => 'customer_id',
        'invoices' => 'customer_id',
        'invoice_items' => ['invoices', 'invoice_id', 'customer_id'],
        'taxes' => ['invoices', 'invoice_id', 'customer_id'],
        'estimates' => 'customer_id',
        'estimate_items' => ['estimates', 'estimate_id', 'customer_id'],
        'payments' => 'customer_id',
        'expenses' => 'customer_id',
        'recurring_invoices' => 'customer_id',
        'custom_field_values' => null,
        'notes' => null,
        'items' => null,
        'units' => null,
        'tax_types' => null,
        'payment_methods' => null,
        'expense_categories' => null,
        'custom_fields' => null,
        'company_settings' => null,
        'accounts' => null,
        'journal_entries' => null,
        'journal_lines' => null,
        'bank_accounts' => null,
        'bank_transactions' => null,
        'vendors' => null,
        'vendor_addresses' => null,
        'bills' => null,
        'bill_items' => null,
        'bill_taxes' => null,
        'bill_payments' => null,
        'tds_sections' => null,
        'tcs_sections' => null,
        'privacy_requests' => null,
        'audit_logs' => null,
    ];

    private const SECRET_PATTERN = '/password|remember_token|token|secret|credential|api_key|private_key/i';
    private const SECRET_SETTING = '/password|secret|token|credential|key$|marketplace/i';

    private $companyId;
    private $cap;
    private $outDir;
    private $parts = [];
    private $buffer = [];
    private $bufferBytes = 0;
    private $counts = [];
    private $oversize = 0;

    public function __construct(int $companyId, string $outDir, int $capBytes = 4000000)
    {
        $this->companyId = $companyId;
        $this->outDir = rtrim($outDir, '/');
        $this->cap = $capBytes;
    }

    /** @return array manifest */
    public function export(?int $customerId = null): array
    {
        if (! is_dir($this->outDir) && ! mkdir($this->outDir, 0750, true)) {
            throw new \RuntimeException('Cannot create '.$this->outDir);
        }

        foreach (self::TABLES as $table => $scope) {
            if ($customerId !== null && $scope === null) {
                continue;
            }
            if (! Schema::hasTable($table)) {
                continue;
            }
            $this->exportTable($table, $scope, $customerId);
        }

        if ($customerId === null) {
            $this->exportUsers();
        }

        $this->flush();

        $manifest = [
            'company_id' => $this->companyId,
            'scope' => $customerId === null ? 'tenant' : 'customer:'.$customerId,
            'generated_at' => gmdate('c'),
            'format' => 'zip parts of NDJSON, one JSON object per line',
            'parts' => $this->parts,
            'row_counts' => $this->counts,
            'oversize_rows' => $this->oversize,
            'excluded' => 'password hashes, remember tokens, API/gateway/SMTP credentials, marketplace token',
            'note' => 'Statutory accounting records are included in full for the data principal / owner; retention rules are in docs/ai-enterprise/06-india-compliance-implementation.md.',
        ];
        file_put_contents($this->outDir.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $manifest;
    }

    private function exportTable(string $table, $scope, ?int $customerId): void
    {
        $query = DB::table($table);

        if ($customerId !== null) {
            if (is_array($scope)) {
                [$parent, $fk, $col] = $scope;
                $query->whereIn($fk, DB::table($parent)->where('company_id', $this->companyId)->where($col, $customerId)->select('id'));
            } else {
                $query->where($scope, $customerId);
                if (Schema::hasColumn($table, 'company_id')) {
                    $query->where('company_id', $this->companyId);
                }
            }
        } elseif (Schema::hasColumn($table, 'company_id')) {
            $query->where('company_id', $this->companyId);
        } else {
            return; // never export a table we cannot scope to the tenant
        }

        $hasId = Schema::hasColumn($table, 'id');
        $rows = $hasId ? $query->orderBy('id')->cursor() : $query->cursor();
        $n = 0;

        foreach ($this->batches($rows, 500) as $batch) {
            foreach ($batch as $row) {
                $this->addLine($table, $this->clean($table, (array) $row));
                $n++;
            }
        }

        $this->counts[$table] = ($this->counts[$table] ?? 0) + $n;
    }

    private function exportUsers(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasTable('user_company')) {
            return;
        }

        $rows = DB::table('users')
            ->whereIn('id', DB::table('user_company')->where('company_id', $this->companyId)->select('user_id'))
            ->orderBy('id')->get(['id', 'name', 'email', 'phone', 'role', 'created_at']);

        foreach ($rows as $row) {
            $this->addLine('users', (array) $row);
        }
        $this->counts['users'] = $rows->count();
    }

    /** @return \Generator<array> */
    private function batches($cursor, int $size)
    {
        $batch = [];
        foreach ($cursor as $row) {
            $batch[] = $row;
            if (count($batch) >= $size) {
                yield $batch;
                $batch = [];
            }
        }
        if ($batch) {
            yield $batch;
        }
    }

    private function clean(string $table, array $row): array
    {
        if ($table === 'company_settings') {
            if (isset($row['option']) && preg_match(self::SECRET_SETTING, (string) $row['option'])) {
                $row['value'] = '[withheld]';
            }

            return $row;
        }

        foreach (array_keys($row) as $col) {
            if (preg_match(self::SECRET_PATTERN, $col)) {
                unset($row[$col]);
            }
        }

        return $row;
    }

    private function addLine(string $table, array $row): void
    {
        $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR)."\n";
        $len = strlen($line);

        if ($this->bufferBytes > 0 && $this->bufferBytes + $len > $this->cap) {
            $this->flush();
        }
        if ($len > $this->cap) {
            $this->oversize++;
        }

        $this->buffer[$table] = ($this->buffer[$table] ?? '').$line;
        $this->bufferBytes += $len;
    }

    private function flush(): void
    {
        if (! $this->buffer) {
            return;
        }

        $n = count($this->parts) + 1;
        $file = sprintf('%s/export-part-%03d.zip', $this->outDir, $n);
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot write '.$file);
        }
        foreach ($this->buffer as $table => $data) {
            $zip->addFromString(sprintf('%s-%03d.ndjson', $table, $n), $data);
        }
        $zip->close();
        @chmod($file, 0640);

        $this->parts[] = ['file' => basename($file), 'bytes' => filesize($file), 'sha256' => hash_file('sha256', $file), 'tables' => array_keys($this->buffer)];
        $this->buffer = [];
        $this->bufferBytes = 0;
    }
}
