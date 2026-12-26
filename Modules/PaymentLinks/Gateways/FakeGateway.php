<?php

namespace Modules\PaymentLinks\Gateways;

/**
 * In-memory gateway for tests and local development: no network, deterministic ids, same HMAC scheme as
 * Razorpay so the webhook path is exercised for real. Inspect ->calls to see what would have been sent.
 */
class FakeGateway implements PaymentGateway
{
    /** @var array<int,array{op:string,credentials:array,params:array}> */
    public $calls = [];

    public $failNext = false;

    public function createLink(array $credentials, array $params): array
    {
        $this->calls[] = ['op' => 'create', 'credentials' => $credentials, 'params' => $params];

        if ($this->failNext) {
            $this->failNext = false;
            throw new GatewayException('Fake gateway failure.');
        }

        // unique per link even across requests (a fresh instance per request restarts the counter, and payment_links has
        // a unique (company, provider, gateway_link_id) key: a second link used to fail with a unique violation)
        $id = 'plink_fake'.str_pad((string) count($this->calls), 6, '0', STR_PAD_LEFT).bin2hex(random_bytes(4));

        return ['id' => $id, 'short_url' => 'https://fake-gateway.test/'.$id, 'status' => 'created'];
    }

    public function cancelLink(array $credentials, string $gatewayLinkId): void
    {
        $this->calls[] = ['op' => 'cancel', 'credentials' => $credentials, 'params' => ['id' => $gatewayLinkId]];
    }

    public function verifySignature(string $rawBody, ?string $signature, string $secret): bool
    {
        return $signature !== null && $secret !== '' && hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature);
    }

    public static function sign(string $rawBody, string $secret): string
    {
        return hash_hmac('sha256', $rawBody, $secret);
    }
}
