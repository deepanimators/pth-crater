<?php

namespace Modules\Approvals\Services;

use Crater\Services\Accounting\LedgerException;
use Crater\Services\Accounting\LedgerService;
use Crater\Services\Accounting\PostingService;
use Crater\Services\Accounting\PurchasePostingService;
use Crater\Services\Audit\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Modules\Approvals\Mail\ApprovalNotificationMail;

/**
 * Amount-based approval workflows. Everything is scoped by company_id and takes the company explicitly.
 *
 *  rule      document_type + amount band + steps (user or role approvers) + mode (sequential | any_of)
 *  request   one per submitted document (journal entries carry their payload and are posted on approval)
 *  action    append-only trail: submit / approve / reject / comment / cancel / supersede (+ on_behalf_of)
 *
 * Posting is gated through ApprovalGate: a document with a matching rule is not in the ledger until approved.
 */
class ApprovalService
{
    public const TYPES = ['bill', 'expense', 'bill_payment', 'journal_entry'];

    /** @var array<int,callable> run after the current operation's transaction committed */
    protected $afterCommit = [];

    // ------------------------------------------------------------------------------ rules

    public function saveRule(int $companyId, ?int $userId, array $data, ?int $ruleId = null): array
    {
        $type = (string) ($data['document_type'] ?? '');
        if (! in_array($type, self::TYPES, true)) {
            throw new ApprovalException('document_type must be one of: '.implode(', ', self::TYPES).'.', 422);
        }
        $min = (int) ($data['min_amount'] ?? 0);
        $max = isset($data['max_amount']) && $data['max_amount'] !== '' ? (int) $data['max_amount'] : null;
        if ($min < 0 || ($max !== null && $max < $min)) {
            throw new ApprovalException('The amount band is invalid (min_amount >= 0, max_amount >= min_amount).', 422);
        }
        $mode = ($data['mode'] ?? 'sequential') === 'any_of' ? 'any_of' : 'sequential';
        $steps = array_values((array) ($data['steps'] ?? []));
        if (! $steps) {
            throw new ApprovalException('A rule needs at least one approver.', 422);
        }

        $members = $this->memberIds($companyId);
        foreach ($steps as $s) {
            $kind = $s['type'] ?? null;
            $ref = trim((string) ($s['ref'] ?? ''));
            if (! in_array($kind, ['user', 'role'], true) || $ref === '') {
                throw new ApprovalException("Each approver needs type 'user' or 'role' and a ref.", 422);
            }
            if ($kind === 'user' && ! in_array((int) $ref, $members, true)) {
                throw new ApprovalException('User '.$ref.' is not a member of this company.', 422);
            }
        }

        return DB::transaction(function () use ($companyId, $userId, $data, $ruleId, $type, $min, $max, $mode, $steps) {
            $row = [
                'name' => mb_substr((string) ($data['name'] ?? ucfirst($type).' approval'), 0, 255), 'document_type' => $type,
                'min_amount' => $min, 'max_amount' => $max, 'mode' => $mode,
                'allow_self_approval' => ! empty($data['allow_self_approval']), 'is_active' => ! array_key_exists('is_active', $data) || (bool) $data['is_active'],
                'updated_at' => now(),
            ];

            if ($ruleId) {
                if (! DB::table('approval_rules')->where('company_id', $companyId)->where('id', $ruleId)->exists()) {
                    throw new ApprovalException('Approval rule not found.', 404);
                }
                DB::table('approval_rules')->where('company_id', $companyId)->where('id', $ruleId)->update($row);
                DB::table('approval_rule_steps')->where('company_id', $companyId)->where('rule_id', $ruleId)->delete();
            } else {
                $ruleId = (int) DB::table('approval_rules')->insertGetId($row + ['company_id' => $companyId, 'created_by' => $userId, 'created_at' => now()]);
            }

            foreach ($steps as $i => $s) {
                DB::table('approval_rule_steps')->insert([
                    'rule_id' => $ruleId, 'company_id' => $companyId, 'step_no' => $mode === 'any_of' ? 1 : $i + 1,
                    'approver_type' => $s['type'], 'approver_ref' => trim((string) $s['ref']), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            AuditService::event('approval_rule_saved', $companyId, 'ApprovalRule', $ruleId, $row['name'], null, $row);

            return $this->rule($companyId, $ruleId);
        });
    }

    public function rule(int $companyId, int $ruleId): array
    {
        $rule = DB::table('approval_rules')->where('company_id', $companyId)->where('id', $ruleId)->first();
        if (! $rule) {
            throw new ApprovalException('Approval rule not found.', 404);
        }

        return (array) $rule + ['steps' => DB::table('approval_rule_steps')->where('company_id', $companyId)->where('rule_id', $ruleId)->orderBy('step_no')->orderBy('id')->get(['step_no', 'approver_type', 'approver_ref'])->map(function ($s) {
            return (array) $s;
        })->all()];
    }

    public function rules(int $companyId): array
    {
        return DB::table('approval_rules')->where('company_id', $companyId)->orderBy('document_type')->orderBy('min_amount')->pluck('id')->map(function ($id) use ($companyId) {
            return $this->rule($companyId, (int) $id);
        })->all();
    }

    public function deleteRule(int $companyId, int $ruleId): void
    {
        $this->rule($companyId, $ruleId);
        if (DB::table('approval_requests')->where('company_id', $companyId)->where('rule_id', $ruleId)->where('status', 'pending')->exists()) {
            throw new ApprovalException('Requests are still pending under this rule; deactivate it instead.', 422);
        }
        DB::table('approval_rule_steps')->where('company_id', $companyId)->where('rule_id', $ruleId)->delete();
        DB::table('approval_rules')->where('company_id', $companyId)->where('id', $ruleId)->delete();
        AuditService::event('approval_rule_deleted', $companyId, 'ApprovalRule', $ruleId, null);
    }

    /** The most specific active rule (highest minimum) whose band contains the amount. */
    public function ruleFor(int $companyId, string $type, int $amount)
    {
        return DB::table('approval_rules')->where('company_id', $companyId)->where('document_type', $type)->where('is_active', true)
            ->where('min_amount', '<=', $amount)->where(function ($q) use ($amount) {
                $q->whereNull('max_amount')->orWhere('max_amount', '>=', $amount);
            })->orderByDesc('min_amount')->orderByDesc('id')->first();
    }

    // ------------------------------------------------------------------------------ requests

    /** Latest live request of a document (superseded / cancelled ones are history). */
    public function current(int $companyId, string $type, int $documentId)
    {
        return DB::table('approval_requests')->where('company_id', $companyId)->where('document_type', $type)->where('document_id', $documentId)
            ->whereIn('status', ['pending', 'approved', 'rejected'])->orderByDesc('id')->first();
    }

    /** @return object|null the request, or null when no rule applies (nothing to approve) */
    public function submit(int $companyId, string $type, ?int $documentId, int $amount, ?int $requesterId, ?string $summary = null, ?array $payload = null)
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new ApprovalException('Unknown document type.', 422);
        }

        $rule = $this->ruleFor($companyId, $type, $amount);
        if (! $rule) {
            return null;
        }

        $existing = $documentId ? $this->current($companyId, $type, $documentId) : null;
        if ($existing && in_array($existing->status, ['pending', 'approved'], true) && (int) $existing->amount === $amount) {
            return $existing;
        }

        $steps = (int) DB::table('approval_rule_steps')->where('company_id', $companyId)->where('rule_id', $rule->id)->max('step_no');
        if ($steps < 1) {
            return null;   // a rule without approvers cannot gate anything
        }

        $request = $this->atomically(function () use ($companyId, $type, $documentId, $amount, $requesterId, $summary, $payload, $rule, $steps, $existing) {
            if ($existing && in_array($existing->status, ['pending', 'approved'], true)) {
                DB::table('approval_requests')->where('id', $existing->id)->where('company_id', $companyId)->update(['status' => 'superseded', 'updated_at' => now()]);
                $this->log($companyId, (int) $existing->id, null, $requesterId, 'supersede', 'Amount changed from '.$this->money((int) $existing->amount).' to '.$this->money($amount).'.');
            }

            $id = (int) DB::table('approval_requests')->insertGetId([
                'company_id' => $companyId, 'rule_id' => $rule->id, 'document_type' => $type, 'document_id' => $documentId, 'amount' => $amount,
                'summary' => $summary ? mb_substr($summary, 0, 255) : null, 'requested_by' => $requesterId, 'status' => 'pending',
                'current_step' => 1, 'total_steps' => $steps, 'payload' => $payload ? json_encode($payload) : null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->log($companyId, $id, 1, $requesterId, 'submit', null);
            $this->afterCommit[] = function () use ($companyId, $id) {
                $this->notifyApprovers($companyId, $id);
            };

            return $this->find($companyId, $id);
        });

        return $request;
    }

    public function find(int $companyId, int $id)
    {
        $req = DB::table('approval_requests')->where('company_id', $companyId)->where('id', $id)->first();
        if (! $req) {
            throw new ApprovalException('Approval request not found.', 404);
        }

        return $req;
    }

    public function approve(int $companyId, int $id, int $userId, ?string $comment = null)
    {
        return $this->decide($companyId, $id, $userId, 'approve', $comment);
    }

    public function reject(int $companyId, int $id, int $userId, ?string $comment = null)
    {
        if (trim((string) $comment) === '') {
            throw new ApprovalException('Say why the request is rejected.', 422);
        }

        return $this->decide($companyId, $id, $userId, 'reject', $comment);
    }

    protected function decide(int $companyId, int $id, int $userId, string $action, ?string $comment)
    {
        return $this->atomically(function () use ($companyId, $id, $userId, $action, $comment) {
            $req = DB::table('approval_requests')->where('company_id', $companyId)->where('id', $id)->lockForUpdate()->first();
            if (! $req) {
                throw new ApprovalException('Approval request not found.', 404);
            }
            if ($req->status !== 'pending') {
                throw new ApprovalException('This request is already '.$req->status.'.', 422);
            }

            $rule = DB::table('approval_rules')->where('company_id', $companyId)->where('id', $req->rule_id)->first();
            $ctx = $this->actorContext($companyId, $req, $rule, $userId);
            if (! $ctx['ok']) {
                throw new ApprovalException($ctx['reason'], 403);
            }

            $this->log($companyId, $id, (int) $req->current_step, $userId, $action, $comment, $ctx['on_behalf_of']);

            if ($action === 'reject') {
                DB::table('approval_requests')->where('id', $id)->where('company_id', $companyId)->update(['status' => 'rejected', 'decided_at' => now(), 'updated_at' => now()]);
                $this->afterCommit[] = function () use ($companyId, $id) {
                    $this->notifyRequester($companyId, $id, 'rejected');
                };

                return $this->find($companyId, $id);
            }

            if ((int) $req->current_step < (int) $req->total_steps) {
                DB::table('approval_requests')->where('id', $id)->where('company_id', $companyId)->update(['current_step' => $req->current_step + 1, 'updated_at' => now()]);
                $this->afterCommit[] = function () use ($companyId, $id) {
                    $this->notifyApprovers($companyId, $id);
                };

                return $this->find($companyId, $id);
            }

            DB::table('approval_requests')->where('id', $id)->where('company_id', $companyId)->update(['status' => 'approved', 'decided_at' => now(), 'updated_at' => now()]);
            $this->release($this->find($companyId, $id));
            $this->afterCommit[] = function () use ($companyId, $id) {
                $this->notifyRequester($companyId, $id, 'approved');
            };

            return $this->find($companyId, $id);
        });
    }

    public function comment(int $companyId, int $id, int $userId, string $text)
    {
        $req = $this->find($companyId, $id);
        if (trim($text) === '') {
            throw new ApprovalException('A comment cannot be empty.', 422);
        }
        if (! $this->involved($companyId, $req, $userId)) {
            throw new ApprovalException('You are not part of this approval.', 403);
        }
        $this->log($companyId, $id, (int) $req->current_step, $userId, 'comment', $text);

        return $req;
    }

    public function cancel(int $companyId, int $id, int $userId)
    {
        $req = $this->find($companyId, $id);
        if ($req->status !== 'pending') {
            throw new ApprovalException('Only a pending request can be cancelled.', 422);
        }
        if ((int) $req->requested_by !== $userId && ! $this->isOwner($companyId, $userId)) {
            throw new ApprovalException('Only the requester or the company owner can cancel a request.', 403);
        }
        DB::table('approval_requests')->where('id', $id)->where('company_id', $companyId)->update(['status' => 'cancelled', 'decided_at' => now(), 'updated_at' => now()]);
        $this->log($companyId, $id, (int) $req->current_step, $userId, 'cancel', null);

        return $this->find($companyId, $id);
    }

    // ------------------------------------------------------------------------------ who can act

    /** @return int[] users allowed to act on the request's current step (before delegation) */
    public function eligibleUsers(int $companyId, $req): array
    {
        $steps = DB::table('approval_rule_steps')->where('company_id', $companyId)->where('rule_id', $req->rule_id)->where('step_no', $req->current_step)->get();
        $ids = [];
        foreach ($steps as $s) {
            $ids = array_merge($ids, $s->approver_type === 'user' ? [(int) $s->approver_ref] : $this->usersWithRole($companyId, $s->approver_ref));
        }

        return array_values(array_unique(array_intersect($ids, $this->memberIds($companyId))));
    }

    /** @return array{ok:bool,reason:?string,on_behalf_of:?int} */
    public function actorContext(int $companyId, $req, $rule, int $userId): array
    {
        $deny = function ($reason) {
            return ['ok' => false, 'reason' => $reason, 'on_behalf_of' => null];
        };

        $eligible = $this->eligibleUsers($companyId, $req);
        $onBehalf = null;

        if (! in_array($userId, $eligible, true)) {
            $onBehalf = DB::table('approval_delegations')->where('company_id', $companyId)->where('to_user_id', $userId)->whereIn('from_user_id', $eligible ?: [0])
                ->whereNull('revoked_at')->where('starts_at', '<=', now())->where('ends_at', '>=', now())->value('from_user_id');
            if (! $onBehalf) {
                return $deny('You are not an approver for this step.');
            }
            $onBehalf = (int) $onBehalf;
        }

        $principal = $onBehalf ?: $userId;
        $allowSelf = $rule && (bool) $rule->allow_self_approval;

        if (! $allowSelf && ((int) $req->requested_by === $userId || (int) $req->requested_by === $principal)) {
            return $deny('You cannot approve a request you submitted.');
        }

        // segregation of duties: one person cannot supply two approvals of the same request
        $already = DB::table('approval_actions')->where('company_id', $companyId)->where('request_id', $req->id)->where('action', 'approve')
            ->where(function ($q) use ($principal, $userId) {
                $q->whereIn('actor_id', [$principal, $userId])->orWhereIn('on_behalf_of', [$principal, $userId]);
            })->exists();
        if ($already) {
            return $deny('You have already approved an earlier step of this request.');
        }

        return ['ok' => true, 'reason' => null, 'on_behalf_of' => $onBehalf];
    }

    protected function involved(int $companyId, $req, int $userId): bool
    {
        if ((int) $req->requested_by === $userId || $this->isOwner($companyId, $userId)) {
            return true;
        }
        $all = DB::table('approval_rule_steps')->where('company_id', $companyId)->where('rule_id', $req->rule_id)->get();
        foreach ($all as $s) {
            $ids = $s->approver_type === 'user' ? [(int) $s->approver_ref] : $this->usersWithRole($companyId, $s->approver_ref);
            if (in_array($userId, $ids, true)) {
                return true;
            }
        }

        return DB::table('approval_delegations')->where('company_id', $companyId)->where('to_user_id', $userId)->whereNull('revoked_at')->where('ends_at', '>=', now())->exists();
    }

    public function visibleTo(int $companyId, int $userId, ?string $status = null): array
    {
        $q = DB::table('approval_requests')->where('company_id', $companyId)->orderByDesc('id')->limit(200);
        if ($status) {
            $q->where('status', $status);
        }
        $owner = $this->isOwner($companyId, $userId);

        return $q->get()->filter(function ($r) use ($companyId, $userId, $owner) {
            return $owner || (int) $r->requested_by === $userId || $this->involved($companyId, $r, $userId);
        })->values()->all();
    }

    public function trail(int $companyId, int $id): array
    {
        $this->find($companyId, $id);

        return DB::table('approval_actions')->where('company_id', $companyId)->where('request_id', $id)->orderBy('id')->get()->map(function ($r) {
            return (array) $r;
        })->all();
    }

    // ------------------------------------------------------------------------------ delegation

    public function delegate(int $companyId, int $actorId, int $fromUserId, int $toUserId, string $startsAt, string $endsAt): int
    {
        if ($actorId !== $fromUserId && ! $this->isOwner($companyId, $actorId)) {
            throw new ApprovalException('You can only delegate your own approvals.', 403);
        }
        $members = $this->memberIds($companyId);
        if ($fromUserId === $toUserId || ! in_array($toUserId, $members, true) || ! in_array($fromUserId, $members, true)) {
            throw new ApprovalException('Choose a different member of this company to delegate to.', 422);
        }
        if (strtotime($endsAt) <= strtotime($startsAt)) {
            throw new ApprovalException('The delegation must end after it starts.', 422);
        }

        $id = (int) DB::table('approval_delegations')->insertGetId([
            'company_id' => $companyId, 'from_user_id' => $fromUserId, 'to_user_id' => $toUserId, 'starts_at' => $startsAt, 'ends_at' => $endsAt,
            'created_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        AuditService::event('approval_delegation_created', $companyId, 'ApprovalDelegation', $id, null, null, ['from' => $fromUserId, 'to' => $toUserId, 'starts_at' => $startsAt, 'ends_at' => $endsAt]);

        return $id;
    }

    public function revokeDelegation(int $companyId, int $actorId, int $id): void
    {
        $d = DB::table('approval_delegations')->where('company_id', $companyId)->where('id', $id)->first();
        if (! $d) {
            throw new ApprovalException('Delegation not found.', 404);
        }
        if ((int) $d->from_user_id !== $actorId && ! $this->isOwner($companyId, $actorId)) {
            throw new ApprovalException('You can only revoke your own delegations.', 403);
        }
        DB::table('approval_delegations')->where('id', $id)->where('company_id', $companyId)->update(['revoked_at' => now(), 'updated_at' => now()]);
        AuditService::event('approval_delegation_revoked', $companyId, 'ApprovalDelegation', $id, null);
    }

    public function delegations(int $companyId, int $userId): array
    {
        $q = DB::table('approval_delegations')->where('company_id', $companyId)->orderByDesc('id')->limit(100);
        if (! $this->isOwner($companyId, $userId)) {
            $q->where(function ($w) use ($userId) {
                $w->where('from_user_id', $userId)->orWhere('to_user_id', $userId);
            });
        }

        return $q->get()->map(function ($r) {
            return (array) $r;
        })->all();
    }

    // ------------------------------------------------------------------------------ release / helpers

    /** Approval granted: let the document into the ledger. */
    protected function release($req): void
    {
        $company = (int) $req->company_id;

        try {
            if ($req->document_type === 'bill' || $req->document_type === 'bill_payment') {
                app(PurchasePostingService::class)->safely($req->document_type, (int) $req->document_id, $company);
            } elseif ($req->document_type === 'expense') {
                app(PostingService::class)->syncExpense((int) $req->document_id, $company);
            } elseif ($req->document_type === 'journal_entry') {
                $payload = json_decode((string) $req->payload, true) ?: [];
                $entry = app(LedgerService::class)->post($company, $payload + ['source_type' => 'manual', 'creator_id' => $req->requested_by]);
                DB::table('approval_requests')->where('id', $req->id)->where('company_id', $company)->update(['result_ref' => $entry->id]);
            }
        } catch (LedgerException $e) {
            throw new ApprovalException('Approval could not be completed: '.$e->getMessage(), 422);
        }

        $this->log($company, (int) $req->id, (int) $req->current_step, null, 'release', null);
    }

    protected function log(int $companyId, int $requestId, ?int $step, ?int $actorId, string $action, ?string $comment, ?int $onBehalf = null): void
    {
        DB::table('approval_actions')->insert([
            'request_id' => $requestId, 'company_id' => $companyId, 'step_no' => $step, 'actor_id' => $actorId, 'on_behalf_of' => $onBehalf,
            'action' => $action, 'comment' => $comment !== null ? mb_substr($comment, 0, 2000) : null, 'created_at' => now(),
        ]);
        AuditService::event('approval_'.$action, $companyId, 'ApprovalRequest', $requestId, null, null, array_filter(['step' => $step, 'on_behalf_of' => $onBehalf]));
    }

    protected $depth = 0;

    /** Transaction + notifications after the OUTERMOST commit (a nested call, e.g. from the posting gate, defers to it). */
    protected function atomically(callable $fn)
    {
        if ($this->depth > 0) {
            return DB::transaction($fn);
        }

        $this->afterCommit = [];
        $this->depth++;
        try {
            $out = DB::transaction($fn);
        } catch (\Throwable $e) {
            $this->afterCommit = [];
            throw $e;
        } finally {
            $this->depth--;
        }

        $callbacks = $this->afterCommit;
        $this->afterCommit = [];
        foreach ($callbacks as $cb) {
            try {
                $cb();
            } catch (\Throwable $e) {
                \Log::channel('stderr')->warning('approval notification failed', ['error' => $e->getMessage()]);
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------------------ people & mail

    public function memberIds(int $companyId): array
    {
        if (Schema::hasTable('user_company')) {
            $ids = DB::table('user_company')->where('company_id', $companyId)->pluck('user_id')->all();
        } else {
            $ids = DB::table('users')->pluck('id')->all();
        }
        $owner = DB::table('companies')->where('id', $companyId)->value('owner_id');

        return array_values(array_unique(array_map('intval', array_merge($ids, $owner ? [$owner] : []))));
    }

    public function isOwner(int $companyId, int $userId): bool
    {
        return (int) DB::table('companies')->where('id', $companyId)->value('owner_id') === $userId;
    }

    protected function usersWithRole(int $companyId, string $role): array
    {
        $role = strtolower(trim($role));
        $ids = [];

        if ($role === 'owner') {
            $owner = DB::table('companies')->where('id', $companyId)->value('owner_id');

            return $owner ? [(int) $owner] : [];
        }

        $ids = array_merge($ids, DB::table('users')->whereRaw('lower(role) = ?', [$role])->pluck('id')->all());

        if (Schema::hasTable('roles') && Schema::hasTable('assigned_roles')) {
            $ids = array_merge($ids, DB::table('assigned_roles')->join('roles', 'roles.id', '=', 'assigned_roles.role_id')
                ->whereRaw('lower(roles.name) = ?', [$role])->where('assigned_roles.entity_type', 'Crater\\Models\\User')->pluck('assigned_roles.entity_id')->all());
        }

        return array_map('intval', $ids);
    }

    protected function notifyApprovers(int $companyId, int $requestId): void
    {
        $req = $this->find($companyId, $requestId);
        $approvers = $this->eligibleUsers($companyId, $req);
        $this->mail($approvers, 'Approval needed: '.$this->describe($req),
            $this->describe($req)." is waiting for your approval (step {$req->current_step} of {$req->total_steps}).\nOpen TUC Book > Approvals to approve or reject it.");
        // mobile push (no-op unless PUSH_ENABLED=true; licence-gated and never throws)
        \Crater\Services\Push\PushEvents::approvalRequested($companyId, $requestId, $approvers, $this->describe($req));
    }

    protected function notifyRequester(int $companyId, int $requestId, string $outcome): void
    {
        $req = $this->find($companyId, $requestId);
        if ($req->requested_by) {
            $this->mail([(int) $req->requested_by], 'Approval '.$outcome.': '.$this->describe($req), $this->describe($req).' was '.$outcome.'.');
        }
    }

    protected function mail(array $userIds, string $subject, string $body): void
    {
        foreach (DB::table('users')->whereIn('id', $userIds ?: [0])->whereNotNull('email')->pluck('email') as $email) {
            Mail::to($email)->send(new ApprovalNotificationMail($subject, $body));
        }
    }

    protected function describe($req): string
    {
        $label = str_replace('_', ' ', $req->document_type);

        return ucfirst($label).($req->summary ? ' "'.$req->summary.'"' : '').' of '.$this->money((int) $req->amount);
    }

    protected function money(int $minor): string
    {
        return number_format($minor / 100, 2);
    }
}
