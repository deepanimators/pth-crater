<?php

namespace Crater\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * A list of the exception types that are not reported.
     *
     * @var array
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed for validation exceptions.
     *
     * @var array
     */
    protected $dontFlash = [
        'password',
        'password_confirmation',
    ];

    /**
     * Error tracking hook (P1-7). No-op unless SENTRY_LARAVEL_DSN is set AND the `sentry/sentry-laravel`
     * package is installed (it binds `sentry` in the container). Nothing here can throw into the request.
     * Package step and scrubbing rules: docs/runbooks/observability.md.
     */
    public function register()
    {
        $this->reportable(function (Throwable $e) {
            if (! config('services.sentry.dsn') ||! $this->shouldReport($e)) {
                return;
            }

            try {
                if (app()->bound('sentry')) {
                    app('sentry')->captureException($e);
                }
            } catch (Throwable $ignored) {
                // observability must never break a request
            }
        });
    }

    /**
     * Report or log an exception.
     *
     * This is a great spot to send exceptions to Sentry, Bugsnag, etc.
     *
     * @param  \Throwable $exception
     * @return void
     */
    public function report(Throwable $exception)
    {
        parent::report($exception);
    }

    /**
     * Render an exception into an HTTP response.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Throwable  $exception
     * @return \Illuminate\Http\Response
     */
    public function render($request, Throwable $exception)
    {
        // Public API (module public-api): one JSON error envelope for everything under /api/public/*.
        if ($request->is('api/public/*') && class_exists(\Modules\PublicApi\Support\ErrorEnvelope::class)) {
            return \Modules\PublicApi\Support\ErrorEnvelope::render($request, $exception);
        }

        return parent::render($request, $exception);
    }
}
