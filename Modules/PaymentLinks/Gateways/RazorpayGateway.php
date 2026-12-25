<?php

namespace Modules\PaymentLinks\Gateways;

use Illuminate\Support\Facades\Http;

/**
 * Razorpay Payment Links (https://razorpay.com/docs/api/payments/payment-links/). Amounts are in paise,
 * which is also our minor unit. Only reached when a company has saved its own credentials; the API base
 * URL is fixed (never taken from input).
 */
class RazorpayGateway implements PaymentGateway
{
    public const BASE = 'https://api.razorpay.com/v1';

    public function createLink(array $credentials, array $params): array
    {
        $body = [
            'amount' => $params['amount'],
            'currency' => $params['currency'],
            'accept_partial' => (bool) $params['accept_partial'],
            'reference_id' => $params['reference_id'],
            'description' => $params['description'],
            'customer' => array_filter($params['customer']),
            'notify' => ['sms' => false, 'email' => false],
            'reminder_enable' => false,
            'notes' => $params['notes'],
        ];
        if ($params['accept_partial']) {
            $body['first_min_partial_amount'] = 100;   // Rs 1 minimum per instalment
        }
        if (! empty($params['expire_by'])) {
            $body['expire_by'] = (int) $params['expire_by'];
        }
        if (! empty($params['callback_url'])) {
            $body['callback_url'] = $params['callback_url'];
            $body['callback_method'] = 'get';
        }

        $response = Http::withBasicAuth($credentials['key_id'], $credentials['key_secret'])
            ->timeout(15)->acceptJson()->post(self::BASE.'/payment_links', $body);

        if (! $response->successful() || ! $response->json('id')) {
            // never echo the provider body verbatim: it can contain request details
            throw new GatewayException('Razorpay refused the payment link ('.$response->status().'): '.($response->json('error.description') ?: 'unknown error'));
        }

        return ['id' => (string) $response->json('id'), 'short_url' => (string) $response->json('short_url'), 'status' => (string) $response->json('status', 'created')];
    }

    public function cancelLink(array $credentials, string $gatewayLinkId): void
    {
        $response = Http::withBasicAuth($credentials['key_id'], $credentials['key_secret'])
            ->timeout(15)->acceptJson()->post(self::BASE.'/payment_links/'.rawurlencode($gatewayLinkId).'/cancel');

        if (! $response->successful()) {
            throw new GatewayException('Razorpay could not cancel the link ('.$response->status().').');
        }
    }

    public function verifySignature(string $rawBody, ?string $signature, string $secret): bool
    {
        if ($signature === null || $signature === '' || $secret === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature);
    }
}
