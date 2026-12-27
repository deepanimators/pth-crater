<?php

namespace Crater\Http\Controllers\V1\Admin\Mobile;

use Crater\Http\Controllers\Controller;
use Crater\Models\UserMfa;
use Crater\Services\Account\AccountDeletionBlocked;
use Crater\Services\Account\AccountDeletionService;
use Crater\Services\Audit\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * The signed-in user's own account: delete-request (with re-authentication), cancel, status, and personal-data export.
 * Own-account endpoints: no ability is needed (every role, including the read-only Auditor, may delete or export their own account).
 */
class AccountController extends Controller
{
    /** Cap per section so the answer stays far below the 4.5 MB response limit. */
    private const EXPORT_ROWS = 500;

    public function deleteRequest(Request $request, AccountDeletionService $service)
    {
        $request->validate([
            'password' => 'required|string',
            'otp' => 'nullable|string|max:32',
        ]);

        $user = $request->user();

        if (! $user->password || ! Hash::check((string) $request->password, $user->password)) {
            return response()->json(['success' => false, 'error' => 'invalid_password', 'message' => 'The password is incorrect.'], 422);
        }

        // TOTP is required when the user enrolled it (a recovery code works too); it is consumed like at login.
        $mfa = UserMfa::confirmedFor($user);
        if ($mfa) {
            if (! $request->filled('otp')) {
                return response()->json(['success' => false, 'error' => 'mfa_required', 'message' => 'Enter your verification code.'], 422);
            }
            if (! $mfa->check((string) $request->otp)) {
                return response()->json(['success' => false, 'error' => 'invalid_otp', 'message' => 'Invalid verification code.'], 422);
            }
        }

        try {
            $out = $service->request($user);
        } catch (AccountDeletionBlocked $e) {
            return response()->json([
                'success' => false,
                'error' => 'account_deletion_blocked',
                'message' => $e->getMessage(),
                'blockers' => $e->blockers,
            ], 409);
        }

        return response()->json([
            'success' => true,
            'data' => $out['request']->toApi() + ['already_requested' => ! $out['created']],
        ], $out['created'] ? 202 : 200);
    }

    public function deleteStatus(Request $request, AccountDeletionService $service)
    {
        $pending = $service->pending($request->user()->id);

        return response()->json([
            'data' => $pending ? $pending->toApi() : null,
            'blockers' => $pending ? [] : $service->blockers($request->user()),
            'grace_days' => (int) config('mobile.account_deletion.grace_days'),
        ]);
    }

    public function cancelDelete(Request $request, AccountDeletionService $service)
    {
        $row = $service->cancel($request->user());

        if (! $row) {
            return response()->json(['success' => false, 'error' => 'no_pending_request', 'message' => 'There is no pending deletion request.'], 404);
        }

        return response()->json(['success' => true, 'data' => $row->toApi()]);
    }

    /** Everything TUC Book holds about the signed-in user (DPDP / GDPR access). Never contains secrets: no password hash, tokens or MFA secret. */
    public function export(Request $request)
    {
        $user = $request->user();
        $id = (int) $user->id;

        $companies = DB::table('companies')->join('user_company', 'user_company.company_id', '=', 'companies.id')
            ->where('user_company.user_id', $id)->get(['companies.id', 'companies.name', 'companies.owner_id']);

        $data = [
            'format_version' => 1,
            'generated_at' => now()->toIso8601String(),
            'profile' => (array) DB::table('users')->where('id', $id)
                ->first(['id', 'name', 'email', 'phone', 'role', 'contact_name', 'company_name', 'website', 'currency_id', 'created_at', 'updated_at']),
            'settings' => DB::table('user_settings')->where('user_id', $id)->pluck('value', 'key')->all(),
            'companies' => $companies->map(function ($c) use ($id) {
                return ['id' => (int) $c->id, 'name' => $c->name, 'is_owner' => (int) $c->owner_id === $id];
            })->all(),
            'mfa' => ['enabled' => (bool) UserMfa::confirmedFor($user)],
            'sessions' => $this->rows('personal_access_tokens', function ($q) use ($id) {
                $q->where('tokenable_type', \Crater\Models\User::class)->where('tokenable_id', $id);
            }, ['name', 'last_used_at', 'created_at']),
            'devices' => $this->rows('device_tokens', function ($q) use ($id) {
                $q->where('user_id', $id);
            }, ['platform', 'app_version', 'company_id', 'last_seen', 'created_at']), // the push token itself is a credential: not exported
            'records_created' => $this->recordsCreated($id, $companies->pluck('id')->all()),
            'privacy' => $this->privacySections($id, $companies->pluck('id')->all()),
            'audit_events' => $this->rows('audit_logs', function ($q) use ($id) {
                $q->where('user_id', $id)->orderByDesc('id');
            }, ['id', 'company_id', 'event', 'auditable_type', 'auditable_id', 'ip', 'created_at']),
            'account_deletion_requests' => $this->rows('account_deletion_requests', function ($q) use ($id) {
                $q->where('user_id', $id);
            }, ['id', 'status', 'requested_at', 'scheduled_for', 'completed_at', 'cancelled_at']),
        ];

        try {
            AuditService::event('personal_data_exported', (int) $request->header('company') ?: null, 'User', $id, 'user #'.$id);
        } catch (\Throwable $e) {
            // never block the export on the audit trail
        }

        return response()->json($data)->header('Content-Disposition', 'attachment; filename="tuc-book-my-data.json"');
    }

    private function rows(string $table, \Closure $where, array $columns): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }
        $have = Schema::getColumnListing($table);
        $q = DB::table($table);
        $where($q);

        return $q->limit(self::EXPORT_ROWS)->get(array_values(array_intersect($columns, $have)))->map(function ($r) {
            return (array) $r;
        })->all();
    }

    /** counts only (the documents themselves belong to the company, not to the user) */
    private function recordsCreated(int $userId, array $companyIds): array
    {
        $out = [];
        foreach (['customers', 'invoices', 'estimates', 'payments', 'expenses', 'recurring_invoices'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'creator_id')) {
                continue;
            }
            foreach ($companyIds as $companyId) {
                $out[] = ['company_id' => (int) $companyId, 'type' => $table,
                    'count' => (int) DB::table($table)->where('company_id', $companyId)->where('creator_id', $userId)->count()];
            }
        }

        return $out;
    }

    /** consent log and privacy requests about this user, through the Privacy module's own exporter (tenant-scoped per company) */
    private function privacySections(int $userId, array $companyIds): array
    {
        $out = [];
        if (! Schema::hasTable('privacy_consents') || ! class_exists(\Modules\Privacy\Services\PrincipalData::class)) {
            return $out;
        }
        foreach ($companyIds as $companyId) {
            try {
                $export = (new \Modules\Privacy\Services\PrincipalData())->export((int) $companyId, 'user', $userId);
                $out[] = ['company_id' => (int) $companyId, 'consents' => $export['sections']['consents'] ?? [], 'privacy_requests' => $export['sections']['privacy_requests'] ?? []];
            } catch (\Throwable $e) {
                // a company whose privacy tables are not migrated simply has nothing to add
            }
        }

        return $out;
    }
}
