<?php

use Illuminate\Support\Facades\Route;
use Modules\PublicApi\Http\Controllers\Management\KeysController;
use Modules\PublicApi\Http\Controllers\Management\WebhooksController;
use Modules\PublicApi\Http\Controllers\PublicV1\ResourceController;
use Modules\PublicApi\Support\ApiException;

/*
| Public API v1 (API-key auth) — /api/public/v1/*
| Order: IP throttle -> key auth (+ per-key rate limit, tenant pin) -> licence gate (module:public-api, errors in the
| public envelope) -> per-route scope -> Idempotency-Key (mutations only).
*/
Route::prefix('api/public/v1')
    ->middleware(['throttle:300,1', 'public-api.auth', 'public-api.module', 'module:public-api'])
    ->group(function () {
        foreach (['customers', 'items', 'invoices', 'estimates', 'payments', 'expenses'] as $resource) {
            Route::get($resource, [ResourceController::class, 'index'])
                ->defaults('resource', $resource)->middleware('public-api.scope:'.$resource.':read');
            Route::get($resource.'/{id}', [ResourceController::class, 'show'])->whereNumber('id')
                ->defaults('resource', $resource)->middleware('public-api.scope:'.$resource.':read');
        }

        Route::middleware('public-api.idempotent')->group(function () {
            Route::post('customers', [ResourceController::class, 'storeCustomer'])->middleware('public-api.scope:customers:write');
            Route::put('customers/{id}', [ResourceController::class, 'updateCustomer'])->whereNumber('id')->middleware('public-api.scope:customers:write');
            Route::post('items', [ResourceController::class, 'storeItem'])->middleware('public-api.scope:items:write');
            Route::put('items/{id}', [ResourceController::class, 'updateItem'])->whereNumber('id')->middleware('public-api.scope:items:write');
            Route::post('expenses', [ResourceController::class, 'storeExpense'])->middleware('public-api.scope:expenses:write');
            Route::put('expenses/{id}', [ResourceController::class, 'updateExpense'])->whereNumber('id')->middleware('public-api.scope:expenses:write');
            Route::post('invoices', [ResourceController::class, 'storeInvoice'])->middleware('public-api.scope:invoices:write');
            Route::put('invoices/{id}', [ResourceController::class, 'updateInvoice'])->whereNumber('id')->middleware('public-api.scope:invoices:write');
            Route::post('estimates', [ResourceController::class, 'storeEstimate'])->middleware('public-api.scope:estimates:write');
            Route::put('estimates/{id}', [ResourceController::class, 'updateEstimate'])->whereNumber('id')->middleware('public-api.scope:estimates:write');
            Route::post('payments', [ResourceController::class, 'storePayment'])->middleware('public-api.scope:payments:write');
            Route::put('payments/{id}', [ResourceController::class, 'updatePayment'])->whereNumber('id')->middleware('public-api.scope:payments:write');
        });
    });

// anything else under /api/public/ is a JSON 404 (never the SPA shell)
Route::any('api/public/{any}', function () {
    throw new ApiException(404, 'not_found', 'The requested resource does not exist.');
})->where('any', '.*');

/*
| Management API (Sanctum session/token, company owner only) — /api/v1/public-api/*
| Keys and webhook endpoints are created here; secrets are returned once.
*/
Route::prefix('api/v1/public-api')
    ->middleware(['api', 'auth:sanctum', 'mfa', 'company', 'module:public-api'])
    ->group(function () {
        Route::get('keys', [KeysController::class, 'index']);
        Route::post('keys', [KeysController::class, 'store']);
        Route::delete('keys/{id}', [KeysController::class, 'destroy']);

        Route::get('webhooks/events', [WebhooksController::class, 'events']);
        Route::get('webhooks/endpoints', [WebhooksController::class, 'index']);
        Route::post('webhooks/endpoints', [WebhooksController::class, 'store']);
        Route::put('webhooks/endpoints/{id}', [WebhooksController::class, 'update']);
        Route::delete('webhooks/endpoints/{id}', [WebhooksController::class, 'destroy']);
        Route::post('webhooks/endpoints/{id}/rotate-secret', [WebhooksController::class, 'rotateSecret']);
        Route::post('webhooks/endpoints/{id}/test', [WebhooksController::class, 'test']);
        Route::get('webhooks/deliveries', [WebhooksController::class, 'deliveries']);
        Route::post('webhooks/deliveries/{id}/replay', [WebhooksController::class, 'replay']);
    });
