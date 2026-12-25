<?php

namespace Crater\Support\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Adds `<table>.company_id = <current tenant>` when the scope is enabled (config tenancy.scope.enabled) and a tenant context
 * exists. Without a context (cron, CLI, customer portal, tests) nothing is added, so this is a safety net for the admin API, not a
 * replacement for the explicit whereCompany() filters.
 */
class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (! config('tenancy.scope.enabled') || TenantContext::isBypassing()) {
            return;
        }

        $companyId = TenantContext::id();

        if ($companyId !== null) {
            $builder->where($model->qualifyColumn('company_id'), $companyId);
        }
    }
}
