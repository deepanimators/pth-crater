<?php

namespace Crater\Policies;

use Crater\Models\Company;
use Crater\Models\User;
use Crater\Support\PlatformAdmin;
use Illuminate\Auth\Access\HandlesAuthorization;
use Silber\Bouncer\BouncerFacade;

class SettingsPolicy
{
    use HandlesAuthorization;

    public function manageCompany(User $user, Company $company)
    {
        if ($user->id == $company->owner_id) {
            return true;
        }

        return false;
    }

    public function manageBackups(User $user)
    {
        return PlatformAdmin::check($user);
    }

    public function manageAccounting(User $user)
    {
        return $user->isOwner();
    }

    public function viewAccounting(User $user)
    {
        return $user->isOwner() || BouncerFacade::can('view-accounting');
    }

    public function managePurchases(User $user)
    {
        return $user->isOwner();
    }

    public function viewAuditLog(User $user)
    {
        return $user->isOwner() || BouncerFacade::can('view-audit-log');
    }

    public function manageFileDisk(User $user)
    {
        return PlatformAdmin::check($user);
    }

    public function manageEmailConfig(User $user)
    {
        return PlatformAdmin::check($user);
    }

    public function manageSettings(User $user)
    {
        return PlatformAdmin::check($user);
    }

    public function platformAdmin(User $user)
    {
        return PlatformAdmin::check($user);
    }
}
