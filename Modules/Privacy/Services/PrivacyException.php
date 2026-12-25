<?php

namespace Modules\Privacy\Services;

/** A business-rule failure of the privacy workflow; the controllers answer it with 422 (404 for an unknown subject). */
class PrivacyException extends \RuntimeException
{
    /** @var int */
    public $status;

    public function __construct(string $message, int $status = 422)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}
