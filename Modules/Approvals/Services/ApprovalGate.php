<?php

namespace Modules\Approvals\Services;

use Crater\Support\Modules\ModuleGate;
use Crater\Support\RequestMemo;
use Illuminate\Support\Facades\Schema;

/**
 * The single question the posting code asks: "may this document enter the ledger?".
 * Free (always true) when the Approvals module is not licensed/enabled for the company, when no rule matches
 * the amount, or when the tables do not exist yet. Otherwise a request is created on first sight and the
 * document is blocked until it is approved. Changing the amount after approval starts a new approval.
 * Fails CLOSED once the module is active: an unexpected error blocks posting (it can be re-run) rather than
 * letting an unapproved document through.
 */
class ApprovalGate
{
    public static function allowsPosting(int $companyId, string $type, int $documentId, int $amount, ?int $requesterId = null): bool
    {
        try {
            if (! self::active($companyId)) {
                return true;
            }

            $svc = app(ApprovalService::class);
            $req = $svc->current($companyId, $type, $documentId);

            if ($req && (int) $req->amount === $amount) {
                return $req->status === 'approved';
            }

            return $svc->submit($companyId, $type, $documentId, $amount, $requesterId) === null;
        } catch (\Throwable $e) {
            \Log::channel('stderr')->error('approval gate failed (posting held)', ['type' => $type, 'id' => $documentId, 'company_id' => $companyId, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Manual journal entries do not exist before they are posted: when a rule matches, the entry is parked as an
     * approval request (posted on approval) and the request id is returned; null = post immediately.
     */
    public static function holdJournal(int $companyId, ?int $userId, array $entry): ?int
    {
        if (! self::active($companyId)) {
            return null;
        }

        $amount = (int) array_sum(array_map(function ($l) {
            return (int) ($l['debit'] ?? 0);
        }, $entry['lines'] ?? []));

        $req = app(ApprovalService::class)->submit($companyId, 'journal_entry', null, $amount, $userId, mb_substr((string) ($entry['memo'] ?? 'Manual journal'), 0, 100), $entry);

        return $req ? (int) $req->id : null;
    }

    public static function active(int $companyId): bool
    {
        try {
            $tables = RequestMemo::remember('approvals.tables', function () {
                return Schema::hasTable('approval_requests');
            });

            return $tables && ModuleGate::allows('approvals', $companyId, true);
        } catch (\Throwable $e) {
            return false;   // licence state unknowable (e.g. kernel tables missing): the module is simply not active
        }
    }
}
