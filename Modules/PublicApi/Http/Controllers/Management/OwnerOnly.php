<?php

namespace Modules\PublicApi\Http\Controllers\Management;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

trait OwnerOnly
{
    protected function owner(Request $request): void
    {
        $user = $request->user();

        if (! $user || ! $user->isOwner()) {
            throw new AuthorizationException('Only the company owner can manage the public API.');
        }
    }

    protected function companyId(Request $request): int
    {
        return (int) $request->header('company');
    }
}
