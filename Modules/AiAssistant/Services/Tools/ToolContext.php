<?php

namespace Modules\AiAssistant\Services\Tools;

/** Who is asking. Built from the authenticated request, never from model output. */
class ToolContext
{
    /** @var int */
    public $companyId;

    /** @var int */
    public $userId;

    public function __construct(int $companyId, int $userId)
    {
        $this->companyId = $companyId;
        $this->userId = $userId;
    }
}
