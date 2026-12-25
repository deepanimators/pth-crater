<?php

namespace Modules\AiAssistant\Services;

/** Provider not configured / unreachable / returned an error. HTTP 503. Never carries provider response bodies. */
class AiUnavailable extends AiException
{
    public function __construct(string $message = 'The AI service is not available right now.')
    {
        parent::__construct($message, 'ai_unavailable');
    }
}
