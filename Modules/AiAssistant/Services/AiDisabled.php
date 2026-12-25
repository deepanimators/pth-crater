<?php

namespace Modules\AiAssistant\Services;

/** AI is off for this company (not enabled / no consent / company or global kill-switch). HTTP 403. */
class AiDisabled extends AiException
{
    /** @var string not_enabled | kill_switch | kill_switch_global */
    public $reason;

    public function __construct(string $reason, string $message = 'The AI assistant is switched off for this company.')
    {
        parent::__construct($message, 'ai_disabled');
        $this->reason = $reason;
    }
}
