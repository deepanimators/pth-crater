<?php

namespace Crater\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * B12: members holding the company role "auditor" may read everything their abilities allow but can never change data,
 * even where an endpoint forgot an ability check. Safe methods pass; writes are refused except for the user's own
 * profile / session / MFA enrolment. The company owner is never restricted.
 */
class EnsureReadOnlyRole
{
    public const ROLE = 'auditor';

    /** path suffixes (after /api/v1/) that an auditor may still write to */
    private const OWN_ACCOUNT = ['auth/logout', 'me', 'me/settings', 'me/upload-avatar'];

    public function handle(Request $request, Closure $next)
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        $user = $request->user();

        if ($user && ! $user->isOwner() && $user->isA(self::ROLE)) {
            $path = trim(preg_replace('#^api/v1/#', '', $request->path()), '/');

            if (! in_array($path, self::OWN_ACCOUNT, true) && strpos($path, 'mfa/') !== 0) {
                return response()->json([
                    'success' => false,
                    'error' => 'read_only_role',
                    'message' => 'The Auditor role is read-only.',
                ], 403);
            }
        }

        return $next($request);
    }
}
