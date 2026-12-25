<?php

namespace Modules\AiAssistant\Services\Tools;

/**
 * A server-side capability the model may call (ADR-004). The model supplies ARGUMENTS ONLY: company and user come from
 * the authenticated request (ToolContext), every query is scoped by company_id, results are row-capped, money is
 * minor-unit integers. There is no SQL / raw table tool. Write tools only create PROPOSALS (ADR-001).
 */
abstract class Tool
{
    abstract public function name(): string;

    abstract public function description(): string;

    /** JSON schema of the arguments (sent to the model). */
    abstract public function parameters(): array;

    /** Laravel validation rules enforced on the arguments before run(). */
    abstract public function rules(): array;

    /** @return array JSON-serialisable result (data, not instructions) */
    abstract public function run(ToolContext $ctx, array $args): array;

    /** Write-capable tools are withheld whenever untrusted content is in play. */
    public function isWrite(): bool
    {
        return false;
    }

    public function spec(): array
    {
        return ['type' => 'function', 'function' => [
            'name' => $this->name(), 'description' => $this->description(), 'parameters' => $this->parameters(),
        ]];
    }

    protected function money(int $minor): string
    {
        return number_format($minor / 100, 2, '.', ',');
    }

    protected function like(string $term): string
    {
        return '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], mb_strtolower($term)).'%';
    }
}
