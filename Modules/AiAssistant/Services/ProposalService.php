<?php

namespace Modules\AiAssistant\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\AiAssistant\Contracts\AuditSink;
use Modules\AiAssistant\Services\Executors\ProposalExecutor;

/**
 * Human-in-the-loop for every AI write (ADR-001). The model can only create a proposal; a signed-in person confirms or
 * rejects it through the API. Each step is audited. A proposal belongs to one company and is looked up with company_id
 * on every call, so ids of other tenants are simply "not found".
 */
class ProposalService
{
    protected $audit;

    public function __construct(AuditSink $audit)
    {
        $this->audit = $audit;
    }

    public function create(int $companyId, int $userId, string $action, array $payload, string $summary): int
    {
        if (! isset(config('ai.executors')[$action])) {
            throw new AiException('Unknown proposal action.');
        }

        $id = (int) DB::table('ai_proposals')->insertGetId([
            'company_id' => $companyId, 'user_id' => $userId, 'action' => $action, 'summary' => mb_substr($summary, 0, 500),
            'payload' => json_encode($payload), 'status' => 'pending',
            'expires_at' => now()->addHours((int) config('ai.limits.proposal_ttl_hours', 24)), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->audit->record('created', $companyId, $userId, 'AiProposal', $id, 'AI proposal: '.$action, ['action' => $action, 'summary' => mb_substr($summary, 0, 200), 'status' => 'pending']);

        return $id;
    }

    public function list(int $companyId, ?string $status = null): array
    {
        return DB::table('ai_proposals')->where('company_id', $companyId)
            ->when($status, function ($q, $s) {
                $q->where('status', $s);
            })
            ->orderByDesc('id')->limit(100)->get()->map(function ($r) {
                $r->payload = json_decode($r->payload, true);
                $r->result = $r->result ? json_decode($r->result, true) : null;

                return $r;
            })->all();
    }

    /** @return array result of the executor */
    public function confirm(int $companyId, int $userId, int $id): array
    {
        $result = null;
        $expired = false;

        try {
            DB::transaction(function () use ($companyId, $userId, $id, &$result, &$expired) {
                $row = DB::table('ai_proposals')->where('company_id', $companyId)->where('id', $id)->lockForUpdate()->first();
                if (! $row) {
                    throw new AiException('Proposal not found.', 'proposal_not_found');
                }
                if ($row->status !== 'pending') {
                    throw new AiException('This proposal is already '.$row->status.'.', 'proposal_not_pending');
                }
                if ($row->expires_at && now()->gt($row->expires_at)) {
                    $expired = true;

                    return;
                }

                $executorClass = config('ai.executors')[$row->action] ?? null;
                $executor = $executorClass ? app($executorClass) : null;
                if (! $executor instanceof ProposalExecutor) {
                    throw new AiException('No executor for this proposal.');
                }

                $result = $executor->execute($companyId, $userId, json_decode($row->payload, true) ?: [], $row);

                DB::table('ai_proposals')->where('id', $id)->update([
                    'status' => 'confirmed', 'result' => json_encode($result), 'decided_by' => $userId, 'decided_at' => now(), 'updated_at' => now(),
                ]);
            });
        } catch (AiException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('[ai] proposal #'.$id.' failed: '.get_class($e).': '.$e->getMessage());
            DB::table('ai_proposals')->where('company_id', $companyId)->where('id', $id)->where('status', 'pending')
                ->update(['status' => 'failed', 'decided_by' => $userId, 'decided_at' => now(), 'updated_at' => now()]);
            $this->audit->record('status_changed', $companyId, $userId, 'AiProposal', $id, 'AI proposal failed', ['status' => 'failed', 'error' => get_class($e)], ['status']);

            throw new AiException('The proposed action could not be completed. Nothing was changed.', 'proposal_failed');
        }

        if ($expired) {
            DB::table('ai_proposals')->where('company_id', $companyId)->where('id', $id)->update(['status' => 'expired', 'updated_at' => now()]);
            $this->audit->record('status_changed', $companyId, $userId, 'AiProposal', $id, 'AI proposal expired', ['status' => 'expired'], ['status']);

            throw new AiException('This proposal has expired.', 'proposal_expired');
        }

        $this->audit->record('status_changed', $companyId, $userId, 'AiProposal', $id, 'AI proposal confirmed', ['status' => 'confirmed', 'result' => $result], ['status']);

        return $result;
    }

    public function reject(int $companyId, int $userId, int $id): void
    {
        $n = DB::table('ai_proposals')->where('company_id', $companyId)->where('id', $id)->where('status', 'pending')
            ->update(['status' => 'rejected', 'decided_by' => $userId, 'decided_at' => now(), 'updated_at' => now()]);

        if ($n !== 1) {
            throw new AiException('Proposal not found or no longer pending.', 'proposal_not_pending');
        }

        $this->audit->record('status_changed', $companyId, $userId, 'AiProposal', $id, 'AI proposal rejected', ['status' => 'rejected'], ['status']);
    }
}
