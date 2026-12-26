<?php

namespace Crater\Services\ServiceApi;

use Crater\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The non-login identity service calls run as (one per company), so audit trails, `creator_id` and observers that
 * expect an authenticated user keep working. It has no usable password (random, never revealed, hash only),
 * a reserved `@service.invalid` address, and no Sanctum token is ever issued for it.
 */
class ServiceUser
{
    public const DOMAIN = 'service.invalid';

    /**
     * Race-safe get-or-create. The pivot row is written only when the user was just created or is genuinely missing
     * (exists-guarded), never blindly on every request (the pivot has no unique index).
     */
    public static function forCompany(int $companyId): User
    {
        $email = 'service+company'.$companyId.'@'.self::DOMAIN;
        $user = User::where('email', $email)->first();

        if (! $user) {
            try {
                $user = new User();
                $user->name = 'TUC Book service integration';
                $user->email = $email;
                $user->password = Str::random(64); // hashed by the model; unknown to everyone, so this account cannot log in
                $user->role = 'service';
                $user->save();
            } catch (QueryException $e) {
                // another request created it first (unique email): read theirs, never 500
                $user = User::where('email', $email)->first();
                if (! $user) {
                    throw $e;
                }
            }
        }

        if (! DB::table('user_company')->where('user_id', $user->id)->where('company_id', $companyId)->exists()) {
            DB::table('user_company')->insert(['user_id' => $user->id, 'company_id' => $companyId]);
        }

        return $user;
    }

    public static function isServiceUser($user): bool
    {
        return $user && is_string($user->email ?? null) && Str::endsWith($user->email, '@'.self::DOMAIN);
    }
}
