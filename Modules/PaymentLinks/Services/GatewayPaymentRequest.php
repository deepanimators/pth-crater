<?php

namespace Modules\PaymentLinks\Services;

use Illuminate\Http\Request;

/** Minimal stand-in for PaymentRequest (which needs an authenticated user and validation). */
class GatewayPaymentRequest extends Request
{
    /** @var array */
    public $payload = [];

    public function getPaymentPayload()
    {
        return $this->payload;
    }
}
