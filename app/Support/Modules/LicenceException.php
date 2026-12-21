<?php

namespace Crater\Support\Modules;

use RuntimeException;

/** A licence token or marketplace exchange was rejected. `$code`-like reason lives in `reason`. */
class LicenceException extends RuntimeException
{
    /** @var string */
    public $reason;

    public function __construct(string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
        $this->reason = $reason;
    }
}
