<?php

namespace Crater\Support\Modules;

/**
 * Static entry point for "may this company use module X?" — for observers, jobs, policies and menus.
 *
 *   ModuleGate::allows('accounting', $companyId)          // read access
 *   ModuleGate::allows('accounting', $companyId, true)    // write access (false while read-only/expired)
 */
class ModuleGate
{
    public static function service(): EntitlementService
    {
        return app(EntitlementService::class);
    }

    public static function state(string $slug, ?int $companyId = null): array
    {
        return self::service()->state($slug, $companyId ?? self::currentCompanyId());
    }

    public static function allows(string $slug, ?int $companyId = null, bool $write = false): bool
    {
        $state = self::state($slug, $companyId);

        return $write ? $state['writable'] : $state['allowed'];
    }

    /** Company of the current request: `company` header if the user belongs to it, else their first company. */
    public static function currentCompanyId(): ?int
    {
        $request = request();
        $header = $request ? $request->header('company') : null;

        if ($header && is_numeric($header)) {
            return (int) $header;
        }

        $user = $request ? $request->user() : null;

        if ($user && method_exists($user, 'companies')) {
            $first = $user->companies()->first();

            return $first ? (int) $first->id : null;
        }

        return null;
    }
}
