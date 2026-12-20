<?php

namespace Crater\Services\Accounting;

use Illuminate\Support\Facades\Log;

/**
 * Collects the documents (invoice / payment / expense) touched during a request or command and
 * posts them once, after everything (items, taxes, due amounts) has been saved. An invoice row is
 * written first and its items and taxes afterwards, so posting from the model event itself would
 * read half-saved data. Failures never break saving a document: they are logged to stderr and the
 * `accounting:backfill` command repairs any drift.
 */
class PostingQueue
{
    /** @var array<string, array<int, int>> type => [id => company_id] */
    protected static $pending = ['invoice' => [], 'payment' => [], 'expense' => []];

    protected static $hooked = false;

    public static function touch(string $type, $id, $companyId): void
    {
        if (! $id || ! $companyId) {
            return;
        }

        self::$pending[$type][(int) $id] = (int) $companyId;
        self::hook();
    }

    protected static function hook(): void
    {
        if (self::$hooked) {
            return;
        }

        self::$hooked = true;

        // HTTP: after the response is built (Kernel::terminate). Console: when the command finishes.
        app()->terminating(function () {
            self::flush();
        });

        app('events')->listen(\Illuminate\Console\Events\CommandFinished::class, function () {
            self::flush();
        });
    }

    public static function flush(): void
    {
        $batch = self::$pending;
        self::$pending = ['invoice' => [], 'payment' => [], 'expense' => []];

        if (! array_filter($batch)) {
            return;
        }

        $posting = app(PostingService::class);

        foreach ($batch as $type => $items) {
            foreach ($items as $id => $companyId) {
                try {
                    if (! $posting->enabled($companyId)) {
                        continue;
                    }

                    $posting->{'sync'.ucfirst($type)}($id, $companyId);
                } catch (\Throwable $e) {
                    Log::channel('stderr')->error('accounting posting failed', [
                        'type' => $type,
                        'id' => $id,
                        'company_id' => $companyId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    public static function reset(): void
    {
        self::$pending = ['invoice' => [], 'payment' => [], 'expense' => []];
    }
}
