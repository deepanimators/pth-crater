<?php

namespace Tests\Unit\Ai;

use Modules\AiAssistant\Services\Executors\ProposalExecutor;

/** Stands in for CreateBillDraftExecutor (which needs the full purchases schema): records what a human confirmed. */
class RecordingExecutor implements ProposalExecutor
{
    /** @var array<int,array> */
    public static $calls = [];

    public function execute(int $companyId, int $userId, array $payload, object $proposal): array
    {
        self::$calls[] = compact('companyId', 'userId', 'payload');

        return ['bill_id' => 1000 + count(self::$calls), 'status' => 'DRAFT'];
    }
}
