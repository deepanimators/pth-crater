<?php

namespace Crater\Services\Accounting;

/**
 * A change touched a locked period. Permanent: retrying cannot succeed until the owner moves the lock,
 * so the posting outbox parks these instead of retrying them.
 */
class PeriodLockedException extends LedgerException
{
    public function __construct(string $lockedUntil)
    {
        parent::__construct('Period is locked until '.date('d/m/Y', strtotime($lockedUntil)));
    }
}
