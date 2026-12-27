<?php

namespace Modules\Privacy\Services;

use Carbon\Carbon;
use Modules\Privacy\Models\PrivacyRequest;

/**
 * Data-principal request workflow: received -> in_progress -> completed | rejected, with an SLA clock (Clock).
 * Types: ACCESS (export), CORRECTION (apply whitelisted identity fields), ERASURE (anonymise, statutory records stay),
 * NOMINEE (a nominee exercises the rights of a deceased / incapacitated principal; recorded, outcome entered by the handler).
 */
class RequestService
{
    /** @var PrincipalData */
    private $data;

    public function __construct(?PrincipalData $data = null)
    {
        $this->data = $data ?: new PrincipalData();
    }

    public function open(int $companyId, array $input, ?int $userId): PrivacyRequest
    {
        $type = strtoupper((string) ($input['type'] ?? ''));
        if (! in_array($type, PrivacyRequest::TYPES, true)) {
            throw new PrivacyException('type must be one of '.implode(', ', PrivacyRequest::TYPES));
        }

        $subjectType = (string) ($input['subject_type'] ?? 'customer');
        $subjectId = isset($input['subject_id']) ? (int) $input['subject_id'] : null;

        if ($subjectId === null && $type !== 'NOMINEE') {
            throw new PrivacyException('subject_id is required for '.$type.' requests.');
        }
        if ($subjectId !== null) {
            PrincipalData::assertExists($companyId, $subjectType, $subjectId);
        }
        if ($type === 'NOMINEE' && (empty($input['nominee_name']) || empty($input['nominee_relation']))) {
            throw new PrivacyException('A nominee request needs nominee_name and nominee_relation.');
        }

        $received = ! empty($input['received_at']) ? Carbon::parse($input['received_at']) : now();

        $request = PrivacyRequest::create([
            'company_id' => $companyId,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'type' => $type,
            'status' => 'received',
            'requested_at' => $received,
            'due_at' => Clock::dueAt($companyId, $received),
            'requester_name' => $input['requester_name'] ?? null,
            'requester_email' => $input['requester_email'] ?? null,
            'nominee_name' => $input['nominee_name'] ?? null,
            'nominee_relation' => $input['nominee_relation'] ?? null,
            'details' => $input['details'] ?? null,
            'handled_by' => $userId,
        ]);
        $request->reference = 'DSR-'.str_pad((string) $request->id, 6, '0', STR_PAD_LEFT);
        $request->save();

        PrivacyAudit::log('privacy.request.open', $companyId, 'PrivacyRequest', $request->id, $request->reference.' '.$type.' received', ['type' => $type, 'subject_type' => $subjectType, 'subject_id' => $subjectId, 'due_at' => $request->due_at->toIso8601String()]);

        return $request;
    }

    public function start(PrivacyRequest $request, ?int $userId): PrivacyRequest
    {
        $this->assertOpen($request);
        $request->update(['status' => 'in_progress', 'handled_by' => $userId ?: $request->handled_by]);
        PrivacyAudit::log('privacy.request.start', $request->company_id, 'PrivacyRequest', $request->id, $request->reference.' in progress');

        return $request;
    }

    /** Move the due date once, by at most privacy.request_max_extension_days, with a reason. */
    public function extend(PrivacyRequest $request, int $days, string $reason): PrivacyRequest
    {
        $this->assertOpen($request);
        if ($request->extended_until) {
            throw new PrivacyException('The deadline was already extended once.');
        }
        $max = (int) config('privacy.request_max_extension_days', 30);
        if ($days < 1 || $days > $max) {
            throw new PrivacyException('The extension must be between 1 and '.$max.' days.');
        }
        if (trim($reason) === '') {
            throw new PrivacyException('A reason is required.');
        }

        $request->update(['extended_until' => $request->due_at->copy()->addDays($days), 'extension_reason' => $reason]);
        PrivacyAudit::log('privacy.request.extend', $request->company_id, 'PrivacyRequest', $request->id, $request->reference.' deadline extended', ['days' => $days]);

        return $request;
    }

    public function reject(PrivacyRequest $request, string $reason, ?int $userId): PrivacyRequest
    {
        $this->assertOpen($request);
        if (trim($reason) === '') {
            throw new PrivacyException('A reason is required to reject a request.');
        }

        $request->update(['status' => 'rejected', 'completed_at' => now(), 'resolution' => $reason, 'handled_by' => $userId ?: $request->handled_by]);
        PrivacyAudit::log('privacy.request.reject', $request->company_id, 'PrivacyRequest', $request->id, $request->reference.' rejected');

        return $request;
    }

    /**
     * Fulfil the request. ACCESS returns the export under 'export'; ERASURE needs confirm=true (it is irreversible);
     * CORRECTION needs 'corrections'; NOMINEE needs 'resolution'.
     *
     * @return array{request:PrivacyRequest,export?:array,actions?:array,changed_fields?:array}
     */
    public function complete(PrivacyRequest $request, array $input, ?int $userId): array
    {
        $this->assertOpen($request);
        $companyId = (int) $request->company_id;
        $out = [];
        $summary = [];

        switch ($request->type) {
            case 'ACCESS':
                $out['export'] = $this->data->export($companyId, $request->subject_type, (int) $request->subject_id);
                $summary = ['row_counts' => $out['export']['row_counts']];
                break;

            case 'CORRECTION':
                $changed = $this->data->correct($companyId, $request->subject_type, (int) $request->subject_id, (array) ($input['corrections'] ?? []));
                $out['changed_fields'] = $changed;
                $summary = ['changed_fields' => $changed];
                break;

            case 'ERASURE':
                if (empty($input['confirm'])) {
                    $plan = $this->data->erase($companyId, $request->subject_type, (int) $request->subject_id, false);
                    throw new PrivacyException('Erasure is irreversible. Planned: '.json_encode($plan['actions']).'. Repeat with confirm=true to anonymise.');
                }
                $erased = $this->data->erase($companyId, $request->subject_type, (int) $request->subject_id, true, (string) ($input['reason'] ?? 'data principal request '.$request->reference));
                $out['actions'] = $erased['actions'];
                $summary = ['actions' => $erased['actions'], 'retained' => 'invoices, payments, ledger lines, GST identifiers and the audit trail (statutory retention)'];
                break;

            case 'NOMINEE':
                if (trim((string) ($input['resolution'] ?? '')) === '') {
                    throw new PrivacyException('Enter the outcome (resolution) for a nominee request.');
                }
                break;
        }

        $request->update([
            'status' => 'completed',
            'completed_at' => now(),
            'summary' => json_encode($summary),
            'resolution' => $input['resolution'] ?? $request->resolution,
            'handled_by' => $userId ?: $request->handled_by,
        ]);

        PrivacyAudit::log('privacy.request.done', $companyId, 'PrivacyRequest', $request->id, $request->reference.' '.$request->type.' completed', ['type' => $request->type] + $summary, $out['changed_fields'] ?? []);

        $out['request'] = $request;

        return $out;
    }

    /**
     * Close a request whose work was done elsewhere (the in-app account deletion erases the user account globally, which a single
     * company's handler must not do). Records the outcome in the register and the audit trail; only ids and counts, no values.
     */
    public function completeExternally(PrivacyRequest $request, array $summary, string $resolution, ?int $userId = null): PrivacyRequest
    {
        $this->assertOpen($request);
        $request->update([
            'status' => 'completed',
            'completed_at' => now(),
            'summary' => json_encode($summary),
            'resolution' => $resolution,
            'handled_by' => $userId ?: $request->handled_by,
        ]);
        PrivacyAudit::log('privacy.request.done', $request->company_id, 'PrivacyRequest', $request->id, $request->reference.' '.$request->type.' completed', ['type' => $request->type] + $summary);

        return $request;
    }

    private function assertOpen(PrivacyRequest $request): void
    {
        if (! $request->isOpen()) {
            throw new PrivacyException('The request is already '.$request->status.'.');
        }
    }
}
