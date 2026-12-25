<?php

namespace Crater\Support\Rbac;

use Crater\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Granular module authorisation: can this user perform <action> (view/create/edit/delete/approve/export) on <module>
 * (accounting, purchases, banking, audit-log) in the current company? Owners always can. Everyone else needs the Bouncer ability
 * "<action>-<module>" granted by one of the company's roles (scope = company, set by the `bouncer` middleware).
 */
class Rbac
{
    public static function ability(string $module, string $action): string
    {
        return $action.'-'.$module;
    }

    public static function allows(?User $user, string $module, string $action): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->isOwner()) {
            return true;
        }

        if (! in_array($action, config('rbac.modules.'.$module, []), true)) {
            return false; // an action the module does not have is never granted to a non-owner
        }

        $gate = Gate::forUser($user);

        foreach (self::candidates($module, $action) as $ability) {
            if ($gate->allows($ability)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Throws the same AuthorizationException (HTTP 403) as $this->authorize(). Not a Gate with arguments on purpose: Bouncer's
     * Gate::before hook reads the first gate argument as a model class.
     */
    public static function authorize(?User $user, string $module, string $action): void
    {
        if (! self::allows($user, $module, $action)) {
            throw new \Illuminate\Auth\Access\AuthorizationException('This action is unauthorized.');
        }
    }

    /** @return string[] */
    private static function candidates(string $module, string $action): array
    {
        $list = [self::ability($module, $action)];

        if (config('rbac.legacy_fallback')) {
            $list = array_merge($list, (array) (config('rbac.legacy_map', [])[$module.'.'.$action] ?? []));
        }

        return $list;
    }

    /**
     * Map an HTTP request to the action it performs: GET/HEAD view (or export on a path ending in /export), POST on an approval
     * verb approve, other POST create, PUT/PATCH edit, DELETE delete.
     */
    public static function actionFor(Request $request): string
    {
        $segment = basename(rtrim($request->path(), '/'));

        if ($request->isMethodSafe()) {
            return $segment === 'export' ? 'export' : 'view';
        }

        switch (strtoupper($request->method())) {
            case 'DELETE':
                return 'delete';
            case 'PUT':
            case 'PATCH':
                return 'edit';
            default:
                return in_array($segment, config('rbac.approve_segments', []), true) ? 'approve' : 'create';
        }
    }

    /** All "<action>-<module>" abilities defined in config/rbac.php. */
    public static function moduleAbilities(): array
    {
        $all = [];
        foreach (config('rbac.modules', []) as $module => $actions) {
            foreach ($actions as $action) {
                $all[] = self::ability($module, $action);
            }
        }

        return $all;
    }
}
