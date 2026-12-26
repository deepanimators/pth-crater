<?php

namespace Crater\Support\Cron;

use Crater\Support\Modules\MarketplaceSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Verifies a scheduler call signed by the TUC Now hub (v2 HMAC with this installation's install secret), so
 * /internal/cron/* no longer needs a hand-managed shared secret.
 *
 * Canonical string (must match the hub's computeSignatureV2):
 *   v2 \n timestamp \n METHOD \n host \n installation id \n path \n sha256(body)
 * Rejects stale timestamps and replays (each signature is accepted once within the window).
 */
class HubSignedRequest
{
    const WINDOW = 300;

    public static function valid(Request $request, ?MarketplaceSettings $settings = null): bool
    {
        $settings = $settings ?: app(MarketplaceSettings::class);
        $secret = (string) $settings->installSecret();
        $installationId = strtolower((string) $settings->installationId());
        $signature = strtolower((string) $request->header('X-Signature'));
        $timestamp = (string) $request->header('X-Timestamp');

        if ($secret === '' || $installationId === '' || $signature === '' || $timestamp === '' || ! ctype_digit($timestamp)) {
            return false;
        }

        if ($request->header('X-Signature-Version') !== '2'
            || strtolower((string) $request->header('X-Installation-Id')) !== $installationId
            || abs(time() - (int) $timestamp) > self::WINDOW) {
            return false;
        }

        $expected = hash_hmac('sha256', implode("\n", [
            'v2', $timestamp, strtoupper($request->method()), strtolower($request->getHost()), $installationId,
            $request->getPathInfo(), hash('sha256', (string) $request->getContent()),
        ]), $secret);

        if (! hash_equals($expected, $signature)) {
            return false;
        }

        // replay: a given signature is accepted once while its timestamp is still inside the window
        return Cache::add('hub-cron-sig:'.$expected, 1, self::WINDOW * 2);
    }
}
