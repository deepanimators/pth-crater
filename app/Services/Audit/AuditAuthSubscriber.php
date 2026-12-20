<?php

namespace Crater\Services\Audit;

use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\DB;

/** Login, logout and failed login (never stores the attempted password). */
class AuditAuthSubscriber
{
    public function onLogin(Login $event): void
    {
        $this->log('login', $event->user, 'Login: '.($event->user->email ?? $event->user->name));
    }

    public function onLogout(Logout $event): void
    {
        if ($event->user) {
            $this->log('logout', $event->user, 'Logout: '.($event->user->email ?? $event->user->name));
        }
    }

    public function onFailed(Failed $event): void
    {
        $login = $event->credentials['email'] ?? $event->credentials['username'] ?? null;

        $this->log('failed_login', $event->user, 'Failed login: '.($login ?: 'unknown'), $login);
    }

    protected function log(string $kind, $user, string $label, ?string $login = null): void
    {
        if (! AuditService::enabled()) {
            return;
        }

        try {
            $userId = $user ? $user->getKey() : null;

            if (! $userId && $login) {
                $userId = DB::table('users')->where('email', $login)->value('id');
            }

            // One row per company the user belongs to, so each tenant's owner sees their own sign-ins.
            $companies = $userId ? DB::table('user_company')->where('user_id', $userId)->limit(5)->pluck('company_id')->all() : [];
            $companies = $companies ?: [null];

            foreach ($companies as $companyId) {
                AuditService::record([
                    'event' => $kind,
                    'company_id' => $companyId,
                    'user_id' => $user ? $user->getKey() : $userId,
                    'user_name' => $user ? $user->name : ($login ?: null),
                    'auditable_type' => 'User',
                    'auditable_id' => $userId,
                    'auditable_label' => $label,
                    'new_values' => $kind === 'failed_login' ? ['login' => $login] : null,
                ]);
            }
        } catch (\Throwable $e) {
            // ignore
        }
    }

    public function subscribe($events): array
    {
        return [
            Login::class => 'onLogin',
            Logout::class => 'onLogout',
            Failed::class => 'onFailed',
        ];
    }
}
