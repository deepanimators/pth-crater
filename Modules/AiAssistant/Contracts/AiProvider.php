<?php

namespace Modules\AiAssistant\Contracts;

use Modules\AiAssistant\Services\AiResponse;

/** One chat-completion round with an LLM. Implementations: GatewayProvider (HTTP), FakeProvider (tests). */
interface AiProvider
{
    /**
     * @param array $messages OpenAI-style messages (system|user|assistant|tool)
     * @param array $tools    OpenAI-style function specs: [['type'=>'function','function'=>['name','description','parameters']]]
     * @param array $options  max_tokens, model, provider_options
     *
     * @throws \Modules\AiAssistant\Services\AiUnavailable when the provider cannot be reached or is not configured
     */
    public function chat(array $messages, array $tools = [], array $options = []): AiResponse;

    public function name(): string;
}
