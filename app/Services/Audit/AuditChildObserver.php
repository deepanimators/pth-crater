<?php

namespace Crater\Services\Audit;

use Illuminate\Database\Eloquent\Model;

/** Observer for rows that are folded into their parent document's audit entry. */
class AuditChildObserver
{
    public function created(Model $model)
    {
        $this->forward($model, 'created');
    }

    public function updated(Model $model)
    {
        $this->forward($model, 'updated');
    }

    public function deleted(Model $model)
    {
        $this->forward($model, 'deleted');
    }

    protected function forward(Model $model, string $action): void
    {
        if (! AuditService::enabled()) {
            return;
        }

        try {
            AuditFolder::childChange($model, $action);
        } catch (\Throwable $e) {
            // never break a save because of auditing
        }
    }
}
