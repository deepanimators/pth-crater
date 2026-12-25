<?php

namespace Modules\AiAssistant\Services;

use Crater\Models\User;
use Crater\Services\Audit\AuditService;
use Modules\AiAssistant\Contracts\AuditSink;

/** Writes AI actions into the tamper-evident, append-only audit log (never throws: AuditService swallows errors). */
class AuditServiceSink implements AuditSink
{
    public function record(string $event, int $companyId, ?int $userId, string $type, $id, string $label, array $new = [], array $changed = []): void
    {
        try {
            $name = $userId ? User::query()->whereKey($userId)->value('name') : null;
        } catch (\Throwable $e) {
            $name = null;
        }

        AuditService::record([
            'event' => $event,
            'company_id' => $companyId,
            'user_id' => $userId,
            'user_name' => $name,
            'auditable_type' => $type,
            'auditable_id' => $id,
            'auditable_label' => $label,
            'new_values' => $new,
            'changed_fields' => $changed,
        ]);
    }
}
