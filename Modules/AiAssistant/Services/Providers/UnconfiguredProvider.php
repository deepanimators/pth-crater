<?php

namespace Modules\AiAssistant\Services\Providers;

use Modules\AiAssistant\Contracts\AiProvider;
use Modules\AiAssistant\Services\AiResponse;
use Modules\AiAssistant\Services\AiUnavailable;

/** Default when AI_PROVIDER is not set: every call fails closed, nothing leaves the server. */
class UnconfiguredProvider implements AiProvider
{
    public function chat(array $messages, array $tools = [], array $options = []): AiResponse
    {
        throw new AiUnavailable('No AI provider is configured on this server.');
    }

    public function name(): string
    {
        return 'none';
    }
}
