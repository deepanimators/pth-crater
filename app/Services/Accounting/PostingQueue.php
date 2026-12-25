<?php

namespace Crater\Services\Accounting;

use Crater\Support\Modules\ModuleGate;
use Illuminate\Support\Facades\Log;

/**
 * Collects the documents (invoice / payment / expense) touched during a request or command and
 * posts them once, after everything (items, taxes, due amounts) has been saved. An invoice row is
 * written first and its items and taxes afterwards, so posting from the model event itself would
 * read half-saved data. Failures never break saving a document: they are logged to stderr and the
 * `accounting:backfill` command repairs any drift. A failed posting is also parked in the `posting_outbox` table
 * (PostingOutbox) and retried with back-off by the HTTP scheduler.
 *
 * Module gate (AGENTS.md): saves of companies without write access to the `accounting` module are not queued.
 * REMOVAL events (document deleted) are never gated: the ledger must not keep entries of documents that are
 * gone just because a licence lapsed. Kill switch: ACCOUNTING_GATE_POSTING=false.
 */
class PostingQueue
{
    /** @var array<string, array<int, int>> type => [id => company_id] */
    protected static $pending = ['invoice' => [], 'payment' => [], 'expense' => []];

    protected static $hooked = false;

    /** @var array<int,bool> per-process memo of the module decision */
    protected static $gate = [];

    public static function touch(string $type, $id, $companyId, bool $removal = false): void
    {
        if (! $id || ! $companyId) {
            return;
        }

        if (! $removal && ! self::moduleAllows((int) $companyId)) {
            return;
        }

        self::$pending[$type][(int) $id] = (int) $companyId;
        self::hook();
    }

    /** May this company post to the ledger (module `accounting`, write access)? Fails open on any error. */
    public static function moduleAllows(int $companyId): bool
    {
        if (! config('accounting.gate_posting', true)) {
            return true;
        }

        if (! isset(self::$gate[$companyId])) {
            try {
                self::$gate[$companyId] = ModuleGate::allows('accounting', $companyId, true);
            } catch (\Throwable $e) {
                return true; // never silently stop posting because the entitlement lookup failed
            }
        }

        return self::$gate[$companyId];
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
                    PostingOutbox::complete($companyId, $type, $id);
                } catch (\Throwable $e) {
                    PostingOutbox::enqueue($companyId, $type, $id, $e->getMessage(), $e instanceof PeriodLockedException ? 'blocked' : 'pending');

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
        self::$gate = [];
        self::$pending = ['invoice' => [], 'payment' => [], 'expense' => []];
    }
}
