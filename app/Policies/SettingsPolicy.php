<?php

namespace Crater\Policies;

use Crater\Models\Company;
use Crater\Models\User;
use Crater\Support\PlatformAdmin;
use Crater\Support\Rbac\Rbac;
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

    /** Owner, or a member whose role grants edit-accounting (granular RBAC, config/rbac.php). */
    public function manageAccounting(User $user)
    {
        return Rbac::allows($user, 'accounting', 'edit');
    }

    public function viewAccounting(User $user)
    {
        return $user->isOwner() || BouncerFacade::can('view-accounting');
    }

    public function managePurchases(User $user)
    {
        return Rbac::allows($user, 'purchases', 'edit');
    }

    public function viewAuditLog(User $user)
    {
        return $user->isOwner() || BouncerFacade::can('view-audit-log');
    }

    public function exportAuditLog(User $user)
    {
        return Rbac::allows($user, 'audit-log', 'export');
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
