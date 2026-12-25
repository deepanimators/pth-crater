<?php

namespace Modules\AiAssistant\Contracts;

/** Where AI actions are audited. Production: the tamper-evident audit log (AuditServiceSink). */
interface AuditSink
{
    public function record(string $event, int $companyId, ?int $userId, string $type, $id, string $label, array $new = [], array $changed = []): void;
}
