<?php

namespace Modules\Privacy\Services;

use Crater\Services\Audit\AuditService;

/**
 * Every privacy action lands in the tamper-evident audit trail. Values are deliberately NOT copied into the trail (it is append-only
 * and cannot be erased): only ids, event names and changed field names go in. Failures never block the operation.
 */
class PrivacyAudit
{
    public static function log(string $event, int $companyId, string $type, $id, string $label, array $new = [], array $changed = []): void
    {
        try {
            AuditService::event($event, $companyId, $type, $id, $label, null, $new ?: null, $changed);
        } catch (\Throwable $e) {
            // the audit trail must never block a privacy operation
        }
    }
}
