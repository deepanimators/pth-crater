<?php

namespace Modules\PublicApi\Support;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * One error shape for everything under /api/public/*:
 *   { "error": { "code": "validation_failed", "message": "...", "details": {...}, "request_id": "req_..." } }
 */
class ErrorEnvelope
{
    public static function requestId($request = null): string
    {
        $request = $request ?: request();
        $id = $request->attributes->get('public_api_request_id');

        if (! $id) {
            $id = 'req_'.bin2hex(random_bytes(8));
            $request->attributes->set('public_api_request_id', $id);
        }

        return $id;
    }

    public static function make($request, int $status, string $code, string $message, array $details = [], array $headers = [])
    {
        $error = ['code' => $code, 'message' => $message, 'request_id' => self::requestId($request)];
        if ($details) {
            $error['details'] = $details;
        }

        return response()->json(['error' => $error], $status, array_merge($headers, ['X-Request-Id' => $error['request_id']]));
    }

    public static function render($request, Throwable $e)
    {
        if ($e instanceof ApiException) {
            return self::make($request, $e->status, $e->errorCode, $e->getMessage(), $e->details, $e->headers);
        }

        if ($e instanceof ValidationException) {
            return self::make($request, 422, 'validation_failed', 'The request is invalid.', $e->errors());
        }

        if ($e instanceof AuthenticationException) {
            return self::make($request, 401, 'unauthenticated', 'A valid API key is required.');
        }

        if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
            return self::make($request, 404, 'not_found', 'The requested resource does not exist.');
        }

        if ($e instanceof ThrottleRequestsException) {
            return self::make($request, 429, 'rate_limited', 'Too many requests.', [], $e->getHeaders());
        }

        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            $code = $status === 405 ? 'method_not_allowed' : ($status === 413 ? 'payload_too_large' : 'http_error');

            return self::make($request, $status, $code, $e->getMessage() ?: 'The request could not be completed.', [], $e->getHeaders());
        }

        return self::make($request, 500, 'internal_error', config('app.debug') ? $e->getMessage() : 'An unexpected error occurred.');
    }
}
