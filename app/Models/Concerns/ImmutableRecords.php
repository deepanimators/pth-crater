<?php

namespace Crater\Models\Concerns;

use Crater\Models\Support\ImmutableBuilder;
use LogicException;

/**
 * Model-layer immutability for append-only tables (journal entries/lines, audit log): defence in depth on top of
 * the Postgres triggers, which sqlite and any non-trigger environment do not have.
 *
 * - Instance save()/update()/delete(): checked in the `updating` / `deleting` events through violatesImmutability().
 * - Mass Eloquent updates/deletes (Model::where(..)->update()/delete(), which fire no model events): refused by
 *   ImmutableBuilder unless they come from a persisted instance (which already passed the events).
 * Inserts are never blocked, so reversal entries and re-posts (new rows linked by reverses_entry_id) keep working.
 * Raw DB::table() writes are the explicit maintenance path (PostingService::bulkReplace) and are not intercepted.
 */
trait ImmutableRecords
{
    public static function bootImmutableRecords(): void
    {
        static::updating(function ($model) {
            if ($reason = $model->violatesImmutability($model->getDirty(), $model->getOriginal())) {
                throw new LogicException(static::class.' is append-only: '.$reason);
            }
        });

        static::deleting(function ($model) {
            if ($reason = $model->violatesImmutability(null, $model->getOriginal())) {
                throw new LogicException(static::class.' is append-only: '.$reason);
            }
        });
    }

    /**
     * @param  array|null  $dirty  changed attributes for an update, null for a delete
     * @return string|null reason when the change must be refused
     */
    abstract protected function violatesImmutability(?array $dirty, array $original): ?string;

    public function newEloquentBuilder($query)
    {
        return new ImmutableBuilder($query);
    }
}
