<?php

namespace Modules\PublicApi\Http\Controllers\Management;

use Crater\Support\Rbac\Rbac;
use Illuminate\Http\Request;

trait OwnerOnly
{
    protected function owner(Request $request): void
    {
        // Name kept for the existing call sites: the owner always passes, other roles need <action>-public-api.
        Rbac::authorize($request->user(), 'public-api', Rbac::actionFor($request));
    }

    protected function companyId(Request $request): int
    {
        return (int) $request->header('company');
    }
}
