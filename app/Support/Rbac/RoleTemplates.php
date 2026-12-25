<?php

namespace Crater\Support\Rbac;

use Silber\Bouncer\BouncerFacade;
use Silber\Bouncer\Database\Role;

/**
 * Seeds the role templates of config/rbac.php for one company. Additive: a role that already exists is left alone (owners may have
 * tuned it) unless $refresh is true, in which case the template abilities are granted (never revoked) again.
 */
class RoleTemplates
{
    /** @return array<string,string> role name => 'created'|'kept'|'refreshed' */
    public static function seed(int $companyId, bool $refresh = false): array
    {
        BouncerFacade::scope()->to($companyId);

        $result = [];

        foreach (config('rbac.templates', []) as $name => $template) {
            $role = Role::where('name', $name)->where('scope', $companyId)->first();
            $created = false;

            if (! $role) {
                $role = Role::create(['name' => $name, 'title' => $template['title'], 'scope' => $companyId]);
                $created = true;
            } elseif (! $refresh) {
                $result[$name] = 'kept';
                continue;
            }

            foreach (self::grants($template) as [$ability, $model]) {
                BouncerFacade::allow($role)->to($ability, $model);
            }

            $result[$name] = $created ? 'created' : 'refreshed';
        }

        BouncerFacade::refresh();

        return $result;
    }

    /**
     * Abilities (key, model) a template grants.
     *
     * @return array<int,array{0:string,1:?string}>
     */
    public static function grants(array $template): array
    {
        $moduleAbilities = Rbac::moduleAbilities();
        $grants = [];

        $modules = $template['modules'] === '*' ? config('rbac.modules', []) : $template['modules'];
        foreach ($modules as $module => $actions) {
            foreach ($actions as $action) {
                $grants[Rbac::ability($module, $action)] = null;
            }
        }

        foreach (config('abilities.abilities', []) as $def) {
            $key = $def['ability'];
            if (in_array($key, $moduleAbilities, true)) {
                continue; // module abilities come only from `modules`
            }
            foreach ($template['legacy'] ?? [] as $pattern) {
                if (self::matches($pattern, $key)) {
                    $grants[$key] = $def['model'];
                    break;
                }
            }
        }

        // module abilities carry no model, so the (key, model) pair is complete
        $out = [];
        foreach ($grants as $key => $model) {
            $out[] = [$key, $model];
        }

        return $out;
    }

    private static function matches(string $pattern, string $key): bool
    {
        if ($pattern === '*') {
            return true;
        }

        if (substr($pattern, -1) === '*') {
            return strpos($key, substr($pattern, 0, -1)) === 0;
        }

        return $pattern === $key;
    }
}
