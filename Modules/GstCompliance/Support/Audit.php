<?php

namespace Modules\GstCompliance\Support;

use Crater\Services\Audit\AuditService;

/**
 * Audit trail for compliance actions. Goes through the hash-chained AuditService (append-only, never blocks a request).
 * Values passed here must not contain credentials, tokens or full signed payloads: only identifiers, statuses and numbers.
 *
 * The audit chain itself is Postgres-only (jsonb, advisory locks), so unit tests on sqlite capture the calls with
 * `Audit::capture()` instead; a real chain write is exercised only on the Neon TEST branch.
 */
class Audit
{
    /** @var callable|null */
    private static $sink;

    public static function capture(?callable $sink): void
    {
        self::$sink = $sink;
    }

    public static function log(string $event, int $companyId, string $type, $id, ?string $label, array $old = [], array $new = []): void
    {
        try {
            if (self::$sink) {
                call_user_func(self::$sink, compact('event', 'companyId', 'type', 'id', 'label', 'old', 'new'));

                return;
            }

            AuditService::event($event, $companyId, $type, $id, $label, $old ?: null, $new ?: null, array_keys($new));
        } catch (\Throwable $e) {
            // auditing must never break the action
        }
    }
}
