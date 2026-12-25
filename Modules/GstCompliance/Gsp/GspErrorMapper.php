<?php

namespace Modules\GstCompliance\Gsp;

/**
 * Vendor / NIC error -> GspException. The vendor-code table is CONFIGURATION (config gst_compliance.error_codes) because the
 * real codes must be confirmed per vendor in their sandbox; unknown codes fall back to the HTTP status. Messages are
 * truncated and never contain request bodies (no credentials in logs).
 */
class GspErrorMapper
{
    public static function fromHttp(int $status, ?array $body, ?string $retryAfterHeader = null): GspException
    {
        $code = self::code($body);
        $message = self::message($body) ?: 'GSP request failed with HTTP '.$status;
        $retryAfter = $retryAfterHeader !== null && ctype_digit($retryAfterHeader) ? (int) $retryAfterHeader : null;

        return self::make($status, $code, $message, $retryAfter, is_array($body) ? $body : []);
    }

    public static function fromCode(string $code, string $message, array $data = []): GspException
    {
        return self::make(200, $code, $message, null, $data);
    }

    private static function make(int $status, ?string $code, string $message, ?int $retryAfter, array $data): GspException
    {
        $message = mb_substr(preg_replace('/\s+/', ' ', $message), 0, 300);
        $map = (array) config('gst_compliance.error_codes', []);

        if ($code !== null && isset($map[$code])) {
            return new GspException($map[$code], $message, $code, $retryAfter, $data);
        }

        if ($status === 401 || $status === 403) {
            $kind = GspException::AUTH;
        } elseif ($status === 404) {
            $kind = GspException::NOT_FOUND;
        } elseif ($status === 409) {
            $kind = GspException::DUPLICATE;
        } elseif ($status === 429) {
            $kind = GspException::RATE_LIMIT;
        } elseif ($status === 408 || $status === 0 || $status >= 500) {
            $kind = GspException::TRANSIENT;
        } elseif ($status === 400 || $status === 422) {
            $kind = GspException::VALIDATION;
        } elseif ($status >= 200 && $status < 300) {
            $kind = GspException::VALIDATION; // HTTP 200 carrying an error code (NIC style) is a business rejection
        } else {
            $kind = GspException::PERMANENT;
        }

        return new GspException($kind, $message, $code, $retryAfter, $data);
    }

    private static function code(?array $body): ?string
    {
        foreach (['ErrorCode', 'error_code', 'errorCode', 'code'] as $k) {
            if (isset($body[$k]) && $body[$k] !== '') {
                return (string) $body[$k];
            }
        }
        $first = $body['ErrorDetails'][0]['ErrorCode'] ?? null;

        return $first !== null ? (string) $first : null;
    }

    private static function message(?array $body): ?string
    {
        foreach (['ErrorMessage', 'error_message', 'errorMessage', 'message', 'error'] as $k) {
            if (isset($body[$k]) && is_string($body[$k]) && $body[$k] !== '') {
                return $body[$k];
            }
        }

        return $body['ErrorDetails'][0]['ErrorMessage'] ?? null;
    }
}
