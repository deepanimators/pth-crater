<?php

namespace Modules\GstCompliance\Gsp;

/**
 * kind:
 *   auth        token expired / rejected -> refresh once, then fail
 *   validation  payload rejected by IRP/EWB/GSP -> NOT retryable, user must fix the document
 *   duplicate   IRN / EWB already exists for this document -> recover the existing record, not an error for the user
 *   not_found   unknown IRN / EWB / period
 *   rate_limit  429 / vendor throttling -> retry with backoff (honour retryAfter)
 *   transient   network, timeout, 5xx, IRP down -> retry with backoff
 *   permanent   everything else (adapter not enabled, bad credentials config ...) -> not retryable
 */
class GspException extends \RuntimeException
{
    public const AUTH = 'auth';
    public const VALIDATION = 'validation';
    public const DUPLICATE = 'duplicate';
    public const NOT_FOUND = 'not_found';
    public const RATE_LIMIT = 'rate_limit';
    public const TRANSIENT = 'transient';
    public const PERMANENT = 'permanent';

    /** @var string */
    public $kind;
    /** @var string|null vendor / NIC error code, e.g. 2150 */
    public $vendorCode;
    /** @var int|null seconds */
    public $retryAfter;
    /** @var array extra data (e.g. the duplicate IRN details the IRP returned) */
    public $data = [];

    public function __construct(string $kind, string $message, ?string $vendorCode = null, ?int $retryAfter = null, array $data = [])
    {
        parent::__construct($message);
        $this->kind = $kind;
        $this->vendorCode = $vendorCode;
        $this->retryAfter = $retryAfter;
        $this->data = $data;
    }

    public function retryable(): bool
    {
        return in_array($this->kind, [self::TRANSIENT, self::RATE_LIMIT], true);
    }
}
