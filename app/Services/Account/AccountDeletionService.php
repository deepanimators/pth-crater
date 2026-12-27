<?php

namespace Crater\Services\Account;

use Crater\Mail\AccountDeletionMail;
use Crater\Models\AccountDeletionRequest;
use Crater\Models\User;
use Crater\Services\Audit\AuditService;
use Crater\Services\Privacy\UserEraser;
use Crater\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Modules\Privacy\Services\RequestService;

/**
 * In-app account deletion (Apple 5.1.1(v), Google Play): request -> grace period -> erasure, cancellable until it runs.
 *
 *  - a user who OWNS a company cannot be erased: ownership must move (POST /transfer/ownership/{user}) or the company be deleted first,
 *    otherwise the company would be left without an owner. request() answers with the blockers (HTTP 409 in the controller);
 *  - erasure = anonymisation (UserEraser): books and the append-only audit trail stay, personal identifiers and credentials go;
 *  - every company the user belonged to gets an ERASURE row in its privacy register (Modules/Privacy, when that module's tables exist),
 *    so each tenant can show how a departing member's data was handled.
 */
class AccountDeletionService
{
    /** @return array<int,array<string,mixed>> empty = deletion allowed */
    public function blockers(User $user): array
    {
        $companies = DB::table('companies')->where('owner_id', $user->id)->orderBy('id')->get(['id', 'name']);
        $mine = DB::table('user_company')->where('user_id', $user->id)->count();
        $blockers = [];

        foreach ($companies as $company) {
            $others = DB::table('user_company')->where('company_id', $company->id)->where('user_id', '!=', $user->id)->count();
            $resolutions = [];
            if ($others > 0) {
                $resolutions[] = 'transfer_ownership';
            }
            if ($mine > 1) {
                $resolutions[] = 'delete_company';
            }
            if (! $resolutions) {
                $resolutions[] = 'contact_support'; // the only member of the only company: the app cannot delete the last company
            }
            $blockers[] = [
                'type' => 'owned_company',
                'company_id' => (int) $company->id,
                'company_name' => $company->name,
                'other_members' => $others,
                'resolutions' => $resolutions,
            ];
        }

        return $blockers;
    }

    public function blockedMessage(array $blockers): string
    {
        $support = collect($blockers)->contains(function ($b) {
            return $b['resolutions'] === ['contact_support'];
        });

        return trans($support ? 'mobile.account_deletion.blocked_support' : 'mobile.account_deletion.blocked');
    }

    public function pending(int $userId): ?AccountDeletionRequest
    {
        return AccountDeletionRequest::where('user_id', $userId)->where('status', AccountDeletionRequest::PENDING)->orderByDesc('id')->first();
    }

    /**
     * @return array{request:AccountDeletionRequest,created:bool,executed:bool}
     *
     * @throws AccountDeletionBlocked
     */
    public function request(User $user): array
    {
        if ($existing = $this->pending($user->id)) {
            return ['request' => $existing, 'created' => false, 'executed' => false];
        }

        $blockers = $this->blockers($user);
        if ($blockers) {
            throw new AccountDeletionBlocked($blockers, $this->blockedMessage($blockers));
        }

        $grace = max(0, (int) config('mobile.account_deletion.grace_days', 14));
        $row = AccountDeletionRequest::create([
            'user_id' => $user->id,
            'status' => AccountDeletionRequest::PENDING,
            'requested_at' => now(),
            'scheduled_for' => now()->addDays($grace),
        ]);

        $this->audit($user->id, 'account_deletion_requested', $row, ['scheduled_for' => $row->scheduled_for->toIso8601String()]);
        $this->mail($user->email, 'requested', ['date' => $row->scheduled_for->toFormattedDateString()]);

        if ($grace === 0) {
            return ['request' => $this->execute($row), 'created' => true, 'executed' => true];
        }

        return ['request' => $row, 'created' => true, 'executed' => false];
    }

    public function cancel(User $user): ?AccountDeletionRequest
    {
        $row = $this->pending($user->id);
        if (! $row) {
            return null;
        }

        $row->update(['status' => AccountDeletionRequest::CANCELLED, 'cancelled_at' => now()]);
        $this->audit($user->id, 'account_deletion_cancelled', $row);
        $this->mail($user->email, 'cancelled');

        return $row;
    }

    /** Erase one due request. A user who became a company owner meanwhile is NOT erased: the request is marked blocked. */
    public function execute(AccountDeletionRequest $row): AccountDeletionRequest
    {
        if ($row->status !== AccountDeletionRequest::PENDING) {
            return $row;
        }

        $user = User::withoutGlobalScopes()->find($row->user_id);
        if (! $user || UserEraser::isErased($user)) {
            $row->update(['status' => AccountDeletionRequest::COMPLETED, 'completed_at' => now(), 'summary' => json_encode(['note' => 'already erased'])]);

            return $row;
        }

        if ($this->blockers($user)) {
            $row->update(['status' => AccountDeletionRequest::BLOCKED, 'summary' => json_encode(['reason' => 'owns_company'])]);
            $this->audit($user->id, 'account_deletion_blocked', $row);

            return $row;
        }

        $email = $user->email;
        $companyIds = DB::table('user_company')->where('user_id', $user->id)->pluck('company_id')->map(function ($id) {
            return (int) $id;
        })->all();

        $register = $this->openRegisterRows($user->id, $companyIds);

        try {
            $result = (new UserEraser())->run($user->id, true);
        } catch (\Throwable $e) {
            foreach ($register as [$companyId, $svc, $req]) {
                try {
                    TenantContext::as($companyId, function () use ($svc, $req) {
                        $svc->reject($req, 'Erasure failed and will be retried.', null);
                    });
                } catch (\Throwable $ignore) {
                }
            }
            throw $e;
        }

        foreach ($register as [$companyId, $svc, $req]) {
            try {
                TenantContext::as($companyId, function () use ($svc, $req, $result) {
                    $svc->completeExternally($req, ['actions' => $result['actions'], 'retained' => 'invoices, payments, ledger lines and the audit trail (statutory retention)'], 'in-app account deletion by the account holder');
                });
            } catch (\Throwable $e) {
                Log::warning('account deletion: privacy register row not closed for company '.$companyId);
            }
        }

        $row->update(['status' => AccountDeletionRequest::COMPLETED, 'completed_at' => now(), 'summary' => json_encode($result['actions'])]);
        foreach ($companyIds ?: [null] as $companyId) {
            $this->audit($user->id, 'account_erased', $row, [], $companyId);
        }
        $this->mail($email, 'completed');

        return $row;
    }

    /** Run by `account:process-deletions` (daily). @return int number of accounts processed */
    public function processDue(): int
    {
        $done = 0;
        if (! Schema::hasTable('account_deletion_requests')) {
            return $done; // migration not applied yet
        }
        $due = AccountDeletionRequest::where('status', AccountDeletionRequest::PENDING)->where('scheduled_for', '<=', now())->orderBy('id')->limit(100)->get();
        foreach ($due as $row) {
            try {
                $this->execute($row);
                $done++;
            } catch (\Throwable $e) {
                Log::warning('account deletion: request '.$row->id.' failed ('.get_class($e).')');
            }
        }

        return $done;
    }

    /** @return array<int,array{0:int,1:RequestService,2:object}> */
    protected function openRegisterRows(int $userId, array $companyIds): array
    {
        $rows = [];
        // the register table always exists (core migration); the Privacy module's migration adds the workflow columns
        if (! Schema::hasTable('privacy_requests') || ! Schema::hasColumn('privacy_requests', 'reference') || ! Schema::hasColumn('privacy_requests', 'due_at')) {
            return $rows;
        }

        foreach ($companyIds as $companyId) {
            try {
                $svc = new RequestService();
                $req = TenantContext::as($companyId, function () use ($svc, $companyId, $userId) {
                    return $svc->open($companyId, [
                        'type' => 'ERASURE', 'subject_type' => 'user', 'subject_id' => $userId,
                        'requester_name' => 'Account holder (in-app request)', 'details' => 'Self-service account deletion from the mobile app.',
                    ], null);
                });
                $rows[] = [$companyId, $svc, $req];
            } catch (\Throwable $e) {
                Log::warning('account deletion: could not open privacy register row for company '.$companyId);
            }
        }

        return $rows;
    }

    protected function audit(int $userId, string $event, AccountDeletionRequest $row, array $new = [], $companyId = null): void
    {
        try {
            $companyId = $companyId ?: (request() ? (int) request()->header('company') : null) ?: null;
            AuditService::event($event, $companyId, 'AccountDeletionRequest', $row->id, 'user #'.$userId, null, $new ?: null);
        } catch (\Throwable $e) {
            // the audit trail must never block the operation
        }
    }

    protected function mail(?string $to, string $kind, array $replace = []): void
    {
        if (! $to) {
            return;
        }
        try {
            Mail::to($to)->send(new AccountDeletionMail(
                trans('mobile.account_deletion.'.$kind.'_subject', $replace),
                trans('mobile.account_deletion.'.$kind.'_body', $replace)
            ));
        } catch (\Throwable $e) {
            Log::warning('account deletion: '.$kind.' e-mail not sent ('.get_class($e).')');
        }
    }
}
