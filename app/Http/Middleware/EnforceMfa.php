<?php

namespace Crater\Http\Middleware;

use Closure;
use Crater\Models\UserMfa;
use Illuminate\Http\Request;
use Laravel\Sanctum\TransientToken;

/**
 * A2: route middleware `mfa`. Session (SPA) users that enrolled TOTP must pass the challenge once per
 * session (403 mfa_required); owner/admin without MFA get 403 mfa_enrolment_required when enforcement is on
 * (after SECURITY_MFA_GRACE_UNTIL). Bearer tokens are minted only after MFA at login, so they pass.
 */
class EnforceMfa
{
    public const SESSION_KEY = 'mfa_verified_user';

    public function handle(Request $request, Closure $next)
    {
        if (! config('security.mfa.enabled')) {
            return $next($request);
        }
        $user = $request->user();
        if (! $user || $request->is('api/v1/mfa/*', 'api/v1/auth/*')) {
            return $next($request);
        }
        $token = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
        if ($token && ! $token instanceof TransientToken) {
            return $next($request);
        }

        $mfa = UserMfa::confirmedFor($user);
        $verified = $request->hasSession() && (int) $request->session()->get(self::SESSION_KEY) === (int) $user->id;

        if ($mfa && ! $verified) {
            return response()->json(['error' => 'mfa_required', 'message' => 'Two-factor verification required.'], 403);
        }

        if (! $mfa && $this->enforcedForAdmins($user) && $this->graceOver() && $this->isPrivileged($user)) {
            return response()->json(['error' => 'mfa_enrolment_required', 'message' => 'Two-factor authentication must be set up for this role.'], 403);
        }

        return $next($request);
    }

    /** Global env flag, or company setting `enforce_mfa_for_admins` = YES on any company the user belongs to
     *  (not the client-supplied `company` header, which could be spoofed to dodge enforcement). */
    private function enforcedForAdmins($user): bool
    {
        if (config('security.mfa.enforce_for_admins')) {
            return true;
        }
        foreach (\DB::table('user_company')->where('user_id', $user->id)->pluck('company_id') as $companyId) {
            if (\Crater\Models\CompanySetting::getSetting('enforce_mfa_for_admins', $companyId) === 'YES') {
                return true;
            }
        }

        return false;
    }

    private function graceOver(): bool
    {
        $until = config('security.mfa.grace_until');

        return ! $until || now()->startOfDay()->gt(\Carbon\Carbon::parse($until)->endOfDay());
    }

    private function isPrivileged($user): bool
    {
        return $user->isSuperAdminOrAdmin() || $user->isOwner();
    }
}
