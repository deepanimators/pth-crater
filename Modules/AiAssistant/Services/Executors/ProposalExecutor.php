<?php

namespace Modules\AiAssistant\Services\Executors;

/** Performs a confirmed proposal. Only ever called by ProposalService::confirm() on behalf of a human. */
interface ProposalExecutor
{
    /**
     * @param object $proposal the ai_proposals row
     * @return array JSON-serialisable result stored on the proposal
     */
    public function execute(int $companyId, int $userId, array $payload, object $proposal): array;
}
