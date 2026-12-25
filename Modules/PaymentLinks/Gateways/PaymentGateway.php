<?php

namespace Modules\PaymentLinks\Gateways;

/**
 * What the payment-links module needs from a payment provider. Implementations: RazorpayGateway (real,
 * HTTPS to api.razorpay.com) and FakeGateway (in-memory, used by tests and local development).
 * $credentials is ['key_id' => ..., 'key_secret' => ...] already decrypted for ONE company.
 */
interface PaymentGateway
{
    /**
     * @param  array{amount:int,currency:string,reference_id:string,description:string,accept_partial:bool,
     *   customer:array,expire_by:?int,callback_url:?string,notes:array}  $params  amount in minor units
     * @return array{id:string,short_url:string,status:string}
     */
    public function createLink(array $credentials, array $params): array;

    public function cancelLink(array $credentials, string $gatewayLinkId): void;

    /** Constant-time check of the webhook signature header against the raw request body. */
    public function verifySignature(string $rawBody, ?string $signature, string $secret): bool;
}
