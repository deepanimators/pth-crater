<?php

namespace Modules\AiAssistant\Services;

/** Provider-neutral result of one chat round. */
class AiResponse
{
    /** @var string|null */
    public $content;

    /** @var array<int,array{id:string,name:string,arguments:array}> */
    public $toolCalls;

    /** @var int */
    public $promptTokens;

    /** @var int */
    public $completionTokens;

    /** @var string|null */
    public $model;

    public function __construct(?string $content = null, array $toolCalls = [], int $promptTokens = 0, int $completionTokens = 0, ?string $model = null)
    {
        $this->content = $content;
        $this->toolCalls = $toolCalls;
        $this->promptTokens = $promptTokens;
        $this->completionTokens = $completionTokens;
        $this->model = $model;
    }

    public function totalTokens(): int
    {
        return $this->promptTokens + $this->completionTokens;
    }
}
