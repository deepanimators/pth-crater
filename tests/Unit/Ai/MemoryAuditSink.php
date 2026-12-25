<?php

namespace Tests\Unit\Ai;

use Modules\AiAssistant\Contracts\AuditSink;

/** Test sink: keeps every audit call (the real audit log is Postgres-only). */
class MemoryAuditSink implements AuditSink
{
    /** @var array<int,array> */
    public $rows = [];

    public function record(string $event, int $companyId, ?int $userId, string $type, $id, string $label, array $new = [], array $changed = []): void
    {
        $this->rows[] = compact('event', 'companyId', 'userId', 'type', 'id', 'label', 'new', 'changed');
    }

    /** @return array<int,array> */
    public function of(string $type, ?string $event = null): array
    {
        return array_values(array_filter($this->rows, function ($r) use ($type, $event) {
            return $r['type'] === $type && ($event === null || $r['event'] === $event);
        }));
    }

    public function json(): string
    {
        return json_encode($this->rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
