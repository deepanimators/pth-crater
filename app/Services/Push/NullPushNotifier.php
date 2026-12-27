<?php

namespace Crater\Services\Push;

/** Used while PUSH_ENABLED is not true: nothing leaves the server. */
class NullPushNotifier implements PushNotifier
{
    public function enabled(): bool
    {
        return false;
    }

    public function notifyUsers(int $companyId, array $userIds, string $title, string $body, array $data = []): array
    {
        return ['sent' => 0, 'failed' => 0, 'removed' => 0, 'skipped' => count($userIds)];
    }

    public function processReceipts(): array
    {
        return ['checked' => 0, 'removed' => 0];
    }
}
