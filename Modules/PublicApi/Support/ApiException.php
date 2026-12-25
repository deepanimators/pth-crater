<?php

namespace Modules\PublicApi\Support;

use RuntimeException;

/** An error the public API answers with the standard envelope. */
class ApiException extends RuntimeException
{
    public $status;
    public $errorCode;
    public $details;
    public $headers;

    public function __construct(int $status, string $errorCode, string $message, array $details = [], array $headers = [])
    {
        parent::__construct($message);
        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->details = $details;
        $this->headers = $headers;
    }
}
