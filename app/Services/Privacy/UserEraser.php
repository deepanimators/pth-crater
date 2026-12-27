<?php

namespace Crater\Services\Privacy;

use Crater\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Erasure of a signed-in user's own account (in-app "delete account"). Like CustomerEraser it ANONYMISES: the users row and its id
 * stay (invoices, payments, ledger lines, approvals and the append-only audit trail point at it through creator_id / user_id and must
 * keep reconciling), but every personal identifier is removed, every credential is destroyed and the user leaves every company.
 *
 * Refuses nothing itself: the caller (AccountDeletionService) has already checked that the user owns no company.
 * The audit_logs rows are NOT edited (tamper-evident chain); the user's name there is a snapshot kept for the statutory period.
 */
class UserEraser
{
    public const NAME_PREFIX = 'Deleted user #';

    public static function isErased($user): bool
    {
        return $user && strpos((string) $user->name, self::NAME_PREFIX) === 0 && $user->email === null;
    }

    /** @return array{executed:bool,actions:array<string,int>} planned (dry run) or executed counts */
    public function run(int $userId, bool $execute): array
    {
        $user = User::withoutGlobalScopes()->find($userId);
        if (! $user) {
            throw new \InvalidArgumentException('User '.$userId.' not found');
        }

        $email = $user->email;
        $actions = [
            'user_row_anonymised' => self::isErased($user) ? 0 : 1,
            'access_tokens_revoked' => $this->count('personal_access_tokens', function ($q) use ($userId) {
                $q->where('tokenable_type', User::class)->where('tokenable_id', $userId);
            }),
            'device_tokens_deleted' => $this->count('device_tokens', function ($q) use ($userId) {
                $q->where('user_id', $userId);
            }),
            'mfa_enrolment_deleted' => $this->count('user_mfa', function ($q) use ($userId) {
                $q->where('user_id', $userId);
            }),
            'settings_deleted' => $this->count('user_settings', function ($q) use ($userId) {
                $q->where('user_id', $userId);
            }),
            'addresses_blanked' => $this->count('addresses', function ($q) use ($userId) {
                $q->where('user_id', $userId);
            }),
            'custom_field_values_deleted' => $this->count('custom_field_values', function ($q) use ($userId) {
                $q->where('custom_field_valuable_type', User::class)->where('custom_field_valuable_id', $userId);
            }),
            'company_memberships_removed' => $this->count('user_company', function ($q) use ($userId) {
                $q->where('user_id', $userId);
            }),
            'password_reset_tokens_deleted' => $email ? $this->count('password_resets', function ($q) use ($email) {
                $q->where('email', $email);
            }) : 0,
        ];

        if (! $execute) {
            return ['executed' => false, 'actions' => $actions];
        }

        DB::transaction(function () use ($userId, $email) {
            $this->delete('personal_access_tokens', function ($q) use ($userId) {
                $q->where('tokenable_type', User::class)->where('tokenable_id', $userId);
            });
            $this->delete('device_tokens', function ($q) use ($userId) {
                $q->where('user_id', $userId);
            });
            $this->delete('user_mfa', function ($q) use ($userId) {
                $q->where('user_id', $userId);
            });
            $this->delete('user_settings', function ($q) use ($userId) {
                $q->where('user_id', $userId);
            });
            $this->delete('custom_field_values', function ($q) use ($userId) {
                $q->where('custom_field_valuable_type', User::class)->where('custom_field_valuable_id', $userId);
            });
            if ($email) {
                $this->delete('password_resets', function ($q) use ($email) {
                    $q->where('email', $email);
                });
            }
            if (Schema::hasTable('addresses')) {
                DB::table('addresses')->where('user_id', $userId)->update([
                    'name' => null, 'address_street_1' => null, 'address_street_2' => null, 'city' => null,
                    'zip' => null, 'phone' => null, 'fax' => null, 'updated_at' => now(),
                ]);
            }
            foreach (['assigned_roles', 'permissions'] as $bouncer) {
                $this->delete($bouncer, function ($q) use ($userId) {
                    $q->where('entity_type', User::class)->where('entity_id', $userId);
                });
            }
            $this->delete('user_company', function ($q) use ($userId) {
                $q->where('user_id', $userId);
            });

            // DB::table on purpose: User::setPasswordAttribute ignores null, and no model events may fire on an erasure
            DB::table('users')->where('id', $userId)->update([
                'name' => self::NAME_PREFIX.$userId,
                'email' => null,
                'phone' => null,
                'password' => null,
                'remember_token' => null,
                'facebook_id' => null,
                'google_id' => null,
                'github_id' => null,
                'contact_name' => null,
                'company_name' => null,
                'website' => null,
                'enable_portal' => false,
                'updated_at' => now(),
            ]);
        });

        try {
            $user->clearMediaCollection('admin_avatar');
        } catch (\Throwable $e) {
            // a missing file on the disk must not undo the erasure
        }

        return ['executed' => true, 'actions' => $actions];
    }

    private function count(string $table, \Closure $where): int
    {
        if (! Schema::hasTable($table)) {
            return 0;
        }
        $q = DB::table($table);
        $where($q);

        return (int) $q->count();
    }

    private function delete(string $table, \Closure $where): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }
        $q = DB::table($table);
        $where($q);
        $q->delete();
    }
}
