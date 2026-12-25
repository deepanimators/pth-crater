<?php

namespace Crater\Policies;

use Crater\Models\Note;
use Crater\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Silber\Bouncer\BouncerFacade;

class NotePolicy
{
    use HandlesAuthorization;

    public function manageNotes(User $user)
    {
        if (BouncerFacade::can('manage-all-notes', Note::class)) {
            return true;
        }

        return false;
    }

    public function viewNotes(User $user)
    {
        if (BouncerFacade::can('view-all-notes', Note::class)) {
            return true;
        }

        return false;
    }

    public function view(User $user, Note $note)
    {
        return BouncerFacade::can('view-all-notes', Note::class) && $user->hasCompany($note->company_id);
    }

    public function update(User $user, Note $note)
    {
        return BouncerFacade::can('manage-all-notes', Note::class) && $user->hasCompany($note->company_id);
    }

    public function delete(User $user, Note $note)
    {
        return $this->update($user, $note);
    }
}
