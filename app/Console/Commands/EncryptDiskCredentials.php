<?php

namespace Crater\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Encrypts file_disks.credentials rows that are still stored as plain JSON.
 * Dry run unless --apply is given. Safe to run repeatedly.
 */
class EncryptDiskCredentials extends Command
{
    protected $signature = 'disks:encrypt-credentials {--apply : Write the encrypted values}';

    protected $description = 'Encrypt plain-JSON file disk credentials at rest';

    public function handle()
    {
        $pending = 0;

        foreach (DB::table('file_disks')->get(['id', 'name', 'credentials']) as $row) {
            $decoded = json_decode((string) $row->credentials, true);

            if (is_array($decoded) && count($decoded) === 1 && isset($decoded['__enc'])) {
                continue;
            }

            $pending++;
            $this->line(($this->option('apply') ? 'encrypting' : 'would encrypt').' disk #'.$row->id.' ('.$row->name.')');

            if ($this->option('apply')) {
                DB::table('file_disks')->where('id', $row->id)->update([
                    'credentials' => json_encode(['__enc' => Crypt::encryptString((string) $row->credentials)]),
                ]);
            }
        }

        $this->info($pending ? "{$pending} disk(s) ".($this->option('apply') ? 'encrypted.' : 'need encryption (run with --apply).') : 'All credentials are already encrypted.');

        return 0;
    }
}
