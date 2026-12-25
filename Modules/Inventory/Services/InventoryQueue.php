<?php

namespace Modules\Inventory\Services;

use Crater\Support\Modules\ModuleGate;
use Illuminate\Support\Facades\Log;

/**
 * Collects invoices / bills touched during a request or command and syncs their stock once, after the document,
 * its items and taxes are completely saved (same pattern as the accounting PostingQueue). Never breaks saving:
 * failures are logged. Documents of companies without a writable Inventory licence are ignored.
 */
class InventoryQueue
{
    /** @var array<string, array<int,int>> */
    protected static $pending = ['invoice' => [], 'bill' => []];

    protected static $hooked = false;

    public static function touch(string $type, $id, $companyId): void
    {
        if (! $id || ! $companyId) {
            return;
        }

        self::$pending[$type][(int) $id] = (int) $companyId;

        if (! self::$hooked) {
            self::$hooked = true;
            app()->terminating(function () {
                self::flush();
            });
            app('events')->listen(\Illuminate\Console\Events\CommandFinished::class, function () {
                self::flush();
            });
        }
    }

    public static function flush(): void
    {
        $batch = self::$pending;
        self::$pending = ['invoice' => [], 'bill' => []];

        foreach ($batch as $type => $items) {
            foreach ($items as $id => $companyId) {
                try {
                    if (! ModuleGate::allows('inventory', $companyId, true) || ! app(InventorySettings::class)->autoPost($companyId)) {
                        continue;
                    }
                    $sync = app(InventoryDocumentSync::class);
                    $type === 'invoice' ? $sync->syncInvoice($id, $companyId) : $sync->syncBill($id, $companyId);
                } catch (\Throwable $e) {
                    Log::error('[inventory] sync of '.$type.' #'.$id.' failed: '.$e->getMessage());
                }
            }
        }
    }

    public static function reset(): void
    {
        self::$pending = ['invoice' => [], 'bill' => []];
    }
}
