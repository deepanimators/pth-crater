<?php

namespace Crater\Support;

use Crater\Models\User;

class PlatformAdmin
{
    public const MASK = '********';

    /** Default deny: only users whose e-mail is in config('platform.admin_emails'). */
    public static function check(?User $user): bool
    {
        if (! $user || ! $user->email) {
            return false;
        }

        return in_array(strtolower($user->email), (array) config('platform.admin_emails', []), true);
    }
}
