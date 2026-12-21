<?php

namespace Crater\Services\ServiceApi;

use RuntimeException;

/** An expected, client-visible failure of a service call: `{error, message, details}` with an HTTP status. */
class ServiceApiException extends RuntimeException
{
    /** @var int */
    public $status;

    /** @var string */
    public $errorCode;

    /** @var array */
    public $details;

    /** @var int|null */
    public $retryAfter;

    public function __construct(int $status, string $errorCode, string $message, array $details = [], ?int $retryAfter = null)
    {
        parent::__construct($message);
        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->details = $details;
        $this->retryAfter = $retryAfter;
    }

    public function render($request)
    {
        $response = response()->json([
            'error' => $this->errorCode,
            'message' => $this->getMessage(),
            'details' => (object) $this->details,
        ], $this->status);

        if ($this->retryAfter) {
            $response->header('Retry-After', (string) $this->retryAfter);
        }

        return $response;
    }

    public function report()
    {
        // expected business errors are not logged as application errors
    }
}
