<?php

namespace Crater\Services\Account;

class AccountDeletionBlocked extends \RuntimeException
{
    /** @var array<int,array<string,mixed>> */
    public $blockers;

    public function __construct(array $blockers, string $message)
    {
        parent::__construct($message);
        $this->blockers = $blockers;
    }
}
