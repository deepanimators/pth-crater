<?php

namespace Crater\Models\Support;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

/** Eloquent builder that refuses mass update()/delete() on append-only models (see ImmutableRecords). */
class ImmutableBuilder extends Builder
{
    public function update(array $values)
    {
        $this->assertFromPersistedInstance('update');

        return parent::update($values);
    }

    public function delete()
    {
        $this->assertFromPersistedInstance('delete');

        return parent::delete();
    }

    /**
     * Model::save()/delete() on a loaded row build their query from that instance (exists = true) after the
     * model events ran; Model::where(..)->update()/delete() build it from a blank instance.
     */
    protected function assertFromPersistedInstance(string $op): void
    {
        if (! $this->model->exists) {
            throw new LogicException(get_class($this->model).' is append-only: mass '.$op.' refused.');
        }
    }
}
