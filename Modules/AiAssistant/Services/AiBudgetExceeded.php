<?php

namespace Modules\AiAssistant\Services;

/** The company's monthly token budget is used up. HTTP 429. */
class AiBudgetExceeded extends AiException
{
    public function __construct(string $message = 'The monthly AI budget of this company is used up.')
    {
        parent::__construct($message, 'ai_budget_exceeded');
    }
}
