<?php

namespace Modules\Privacy\Services;

use Modules\Privacy\Models\PrivacyConsent;

class ConsentService
{
    public const ACTIONS = ['granted', 'withdrawn'];

    /** Append one line to the consent log (never updates or deletes a previous line). */
    public function record(int $companyId, string $subjectType, ?int $subjectId, ?string $subjectRef, string $purpose, string $action, ?string $noticeVersion, string $source, ?int $userId): PrivacyConsent
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new PrivacyException('action must be granted or withdrawn');
        }
        if ($subjectId === null && ! $subjectRef) {
            throw new PrivacyException('Give a subject_id or a subject_ref (e-mail or phone).');
        }
        if ($subjectId !== null) {
            PrincipalData::assertExists($companyId, $subjectType, $subjectId);
        }

        $consent = PrivacyConsent::create([
            'company_id' => $companyId,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'subject_ref' => $subjectRef,
            'purpose' => $purpose,
            'action' => $action,
            'notice_version' => $noticeVersion,
            'source' => $source,
            'recorded_by' => $userId,
            'recorded_at' => now(),
        ]);

        PrivacyAudit::log('privacy.consent.'.($action === 'granted' ? 'grant' : 'withdraw'), $companyId, 'PrivacyConsent', $consent->id, 'Consent '.$action.' ('.$purpose.')', ['subject_type' => $subjectType, 'subject_id' => $subjectId, 'purpose' => $purpose]);

        return $consent;
    }

    /** Latest line per purpose for one principal: what they currently consent to. @return array<string,array> */
    public function current(int $companyId, string $subjectType, ?int $subjectId, ?string $subjectRef = null): array
    {
        $query = PrivacyConsent::where('company_id', $companyId)->where('subject_type', $subjectType);
        $subjectId !== null ? $query->where('subject_id', $subjectId) : $query->where('subject_ref', $subjectRef);

        $state = [];
        foreach ($query->orderBy('id')->get() as $line) {
            $state[$line->purpose] = ['purpose' => $line->purpose, 'action' => $line->action, 'since' => $line->recorded_at, 'notice_version' => $line->notice_version];
        }

        return array_values($state);
    }
}
