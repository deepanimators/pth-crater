<?php

namespace Modules\GstCompliance\Outbox;

/** Adapts a service's perform/fail method pair to an OutboxHandler. */
class ServiceJob implements OutboxHandler
{
    private $perform;
    private $fail;

    public function __construct(callable $perform, callable $fail)
    {
        $this->perform = $perform;
        $this->fail = $fail;
    }

    public function handle(object $row, array $payload): array
    {
        return call_user_func($this->perform, $row, $payload);
    }

    public function failed(object $row, array $payload, string $message): void
    {
        call_user_func($this->fail, $row, $payload, $message);
    }
}
