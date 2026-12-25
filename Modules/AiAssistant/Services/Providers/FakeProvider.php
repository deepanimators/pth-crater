<?php

namespace Modules\AiAssistant\Services\Providers;

use Modules\AiAssistant\Contracts\AiProvider;
use Modules\AiAssistant\Services\AiResponse;

/**
 * Scripted provider for tests and demos: never touches the network. Queue responses with push(); every request it
 * receives is kept in $requests so tests can assert what would have been sent to a real model.
 */
class FakeProvider implements AiProvider
{
    /** @var array<int,AiResponse|callable> */
    protected $script = [];

    /** @var array<int,array{messages:array,tools:array,options:array}> */
    public $requests = [];

    /** @param AiResponse|callable $response callable(array $messages, array $tools): AiResponse */
    public function push($response): self
    {
        $this->script[] = $response;

        return $this;
    }

    public static function say(string $text, int $prompt = 100, int $completion = 20): AiResponse
    {
        return new AiResponse($text, [], $prompt, $completion, 'fake-model');
    }

    public static function call(string $tool, array $arguments, string $id = 'call_1', int $prompt = 100, int $completion = 20): AiResponse
    {
        return new AiResponse(null, [['id' => $id, 'name' => $tool, 'arguments' => $arguments]], $prompt, $completion, 'fake-model');
    }

    public function chat(array $messages, array $tools = [], array $options = []): AiResponse
    {
        $this->requests[] = ['messages' => $messages, 'tools' => $tools, 'options' => $options];

        $next = array_shift($this->script);
        if ($next instanceof \Closure || is_callable($next)) {
            $next = $next($messages, $tools);
        }

        return $next ?: self::say('(fake provider: no scripted response)', 10, 5);
    }

    public function name(): string
    {
        return 'fake';
    }

    /** Tool names offered in the n-th request. */
    public function toolNames(int $request): array
    {
        return array_map(function ($t) {
            return $t['function']['name'];
        }, $this->requests[$request]['tools'] ?? []);
    }

    /** All text that was sent to the model in the n-th request (for PII assertions). */
    public function sentText(int $request): string
    {
        return json_encode($this->requests[$request]['messages'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
