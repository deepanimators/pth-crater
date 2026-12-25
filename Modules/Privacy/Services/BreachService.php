<?php

namespace Modules\Privacy\Services;

use Carbon\Carbon;
use Modules\Privacy\Models\PrivacyBreach;

/** Breach register: the notification clock starts when the breach is discovered (privacy.breach_notify_hours, default 72). */
class BreachService
{
    public function report(int $companyId, array $input, ?int $userId): PrivacyBreach
    {
        $severity = $input['severity'] ?? 'medium';
        if (! in_array($severity, PrivacyBreach::SEVERITIES, true)) {
            throw new PrivacyException('severity must be one of '.implode(', ', PrivacyBreach::SEVERITIES));
        }

        $discovered = ! empty($input['discovered_at']) ? Carbon::parse($input['discovered_at']) : now();

        $breach = PrivacyBreach::create([
            'company_id' => $companyId,
            'title' => $input['title'],
            'description' => $input['description'] ?? null,
            'severity' => $severity,
            'status' => 'open',
            'occurred_at' => ! empty($input['occurred_at']) ? Carbon::parse($input['occurred_at']) : null,
            'discovered_at' => $discovered,
            'board_notify_due_at' => Clock::breachDueAt($discovered),
            'affected_principals' => $input['affected_principals'] ?? null,
            'data_categories' => $input['data_categories'] ?? null,
            'containment' => $input['containment'] ?? null,
            'reported_by' => $userId,
        ]);
        $breach->reference = 'BRH-'.str_pad((string) $breach->id, 5, '0', STR_PAD_LEFT);
        $breach->save();

        PrivacyAudit::log('privacy.breach.report', $companyId, 'PrivacyBreach', $breach->id, $breach->reference.' reported', ['severity' => $severity, 'board_notify_due_at' => $breach->board_notify_due_at->toIso8601String()]);

        return $breach;
    }

    public function update(PrivacyBreach $breach, array $input): PrivacyBreach
    {
        $this->assertNotClosed($breach);
        $fields = array_intersect_key($input, array_flip(['title', 'description', 'severity', 'affected_principals', 'data_categories', 'containment', 'root_cause', 'occurred_at']));
        if (isset($fields['severity']) && ! in_array($fields['severity'], PrivacyBreach::SEVERITIES, true)) {
            throw new PrivacyException('severity must be one of '.implode(', ', PrivacyBreach::SEVERITIES));
        }
        if (isset($input['status']) && $input['status'] === 'contained') {
            $fields['status'] = 'contained';
        }

        // discovered_at (the clock start) is immutable on purpose
        $breach->update($fields);
        PrivacyAudit::log('privacy.breach.update', $breach->company_id, 'PrivacyBreach', $breach->id, $breach->reference.' updated', [], array_keys($fields));

        return $breach;
    }

    public function notifyBoard(PrivacyBreach $breach, $at = null): PrivacyBreach
    {
        $this->assertNotClosed($breach);
        if ($breach->board_notified_at) {
            throw new PrivacyException('The Board was already notified.');
        }

        $when = $at ? Carbon::parse($at) : now();
        $breach->update(['board_notified_at' => $when]);
        PrivacyAudit::log('privacy.breach.board', $breach->company_id, 'PrivacyBreach', $breach->id, $breach->reference.' Board notified', ['within_clock' => $when->lessThanOrEqualTo($breach->board_notify_due_at)]);

        return $breach;
    }

    public function notifyPrincipals(PrivacyBreach $breach, $at = null): PrivacyBreach
    {
        $this->assertNotClosed($breach);
        if ($breach->principals_notified_at) {
            throw new PrivacyException('The affected principals were already notified.');
        }

        $breach->update(['principals_notified_at' => $at ? Carbon::parse($at) : now()]);
        PrivacyAudit::log('privacy.breach.principals', $breach->company_id, 'PrivacyBreach', $breach->id, $breach->reference.' principals notified');

        return $breach;
    }

    public function close(PrivacyBreach $breach, string $rootCause): PrivacyBreach
    {
        $this->assertNotClosed($breach);
        if (! $breach->board_notified_at) {
            throw new PrivacyException('Record the Board notification before closing the breach.');
        }
        if (trim($rootCause) === '') {
            throw new PrivacyException('A root cause is required to close a breach.');
        }

        $breach->update(['status' => 'closed', 'closed_at' => now(), 'root_cause' => $rootCause]);
        PrivacyAudit::log('privacy.breach.close', $breach->company_id, 'PrivacyBreach', $breach->id, $breach->reference.' closed');

        return $breach;
    }

    private function assertNotClosed(PrivacyBreach $breach): void
    {
        if ($breach->status === 'closed') {
            throw new PrivacyException('The breach is closed.');
        }
    }
}
