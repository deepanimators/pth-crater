<?php

namespace Crater\Services\Push;

/**
 * Sends a push notification to every registered device of the given users, for one company.
 * Implementations never throw: a push failure must not fail the business operation that caused it.
 */
interface PushNotifier
{
    /** False for the null implementation (PUSH_ENABLED is not true). */
    public function enabled(): bool;

    /**
     * @param  int[]  $userIds  only members of $companyId receive anything
     * @param  array  $data  small JSON payload for deep links, e.g. ['type' => 'approval.requested', 'id' => 12]
     * @return array{sent:int,failed:int,removed:int,skipped:int}
     */
    public function notifyUsers(int $companyId, array $userIds, string $title, string $body, array $data = []): array;

    /**
     * Read Expo receipts for tickets stored by notifyUsers() and drop tokens Expo reports as unregistered.
     *
     * @return array{checked:int,removed:int}
     */
    public function processReceipts(): array;
}
