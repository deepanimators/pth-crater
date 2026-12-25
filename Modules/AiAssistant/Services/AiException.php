<?php

namespace Modules\AiAssistant\Services;

/** Business-rule failure of the AI module (controllers answer 422 unless a subclass says otherwise). */
class AiException extends \RuntimeException
{
    /** @var string machine readable code for API clients */
    public $errorCode = 'ai_error';

    public function __construct(string $message = '', string $errorCode = 'ai_error')
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
    }
}
