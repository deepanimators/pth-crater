<?php

namespace Modules\GstCompliance\Outbox;

use Illuminate\Support\Facades\Schema;
use Modules\GstCompliance\Ewb\EwayBillService;

/**
 * Scheduler entry point (SchedulerRunner task `gst_compliance`, triggered by GET|POST /internal/cron/run). Never throws:
 * a missing migration or a failing GSP must not stop the other scheduler tasks.
 */
class OutboxRunner
{
    public static function run(float $timeLeft): array
    {
        try {
            if (! Schema::hasTable('gst_outbox')) {
                return ['skipped' => 'not_migrated'];
            }
            if (config('gst_compliance') === null) {
                config(['gst_compliance' => require __DIR__.'/../config.php']);
            }

            $out = app(OutboxService::class)->process(max(1.0, $timeLeft - 2));
            if (Schema::hasTable('gst_ewaybills')) {
                $out['ewb_expired'] = app(EwayBillService::class)->sweepExpired();
            }

            return $out;
        } catch (\Throwable $e) {
            return ['error' => substr(get_class($e).': '.$e->getMessage(), 0, 200)];
        }
    }
}
