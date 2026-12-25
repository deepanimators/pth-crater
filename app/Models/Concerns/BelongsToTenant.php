<?php

namespace Crater\Models\Concerns;

use Crater\Support\Tenancy\TenantScope;

/**
 * Opt-in tenant scope: `use BelongsToTenant;` on a model whose table has a `company_id` column.
 * Use `Model::withoutGlobalScope(TenantScope::class)` or TenantContext::bypass() for deliberate cross-tenant reads.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope());
    }
}
