<?php

namespace Modules\GstCompliance\Outbox;

interface OutboxHandler
{
    /**
     * Perform the job. Return a result array on success; throw GspException to fail (retryable kinds are retried with backoff,
     * everything else goes dead immediately).
     */
    public function handle(object $row, array $payload): array;

    /** Called once when the job will not be retried any more (non-retryable error or attempts exhausted). */
    public function failed(object $row, array $payload, string $message): void;
}
