<?php

use Crater\Http\Controllers\V1\Service\CreditNotesController;
use Crater\Http\Controllers\V1\Service\CustomersController;
use Crater\Http\Controllers\V1\Service\DocumentsController;
use Crater\Http\Controllers\V1\Service\InvoicesController;
use Illuminate\Support\Facades\Route;

/*
| Hub <-> TUC Book service API (contract v1). Loaded by RouteServiceProvider under prefix `api` / group `api`.
| Everything sits behind `service-api` (SERVICE_API_KEYS_ENABLED, default off => 404). Calls authenticate with
| `service-key:<scope>` (Bearer tbk_live_...), never with sessions or Sanctum tokens; the per-IP throttle of the `api`
| group is replaced by the per-key limiter. See docs/integrations/hub-billing.md.
*/
Route::prefix('v1/service')->middleware('service-api')->withoutMiddleware('throttle:180,1')->group(function () {
    Route::get('/ping', [DocumentsController::class, 'ping'])->middleware('service-key');

    Route::put('/customers/by-ref/{external_ref}', [CustomersController::class, 'upsert'])
        ->where('external_ref', '[^/]+')->middleware('service-key:customers:write');

    Route::post('/invoices', [InvoicesController::class, 'store'])->middleware(['service-key:invoices:write', 'idempotent']);
    Route::post('/invoices/{id}/payments', [InvoicesController::class, 'payment'])
        ->where('id', '[0-9]+')->middleware(['service-key:payments:write', 'idempotent']);
    Route::post('/credit-notes', [CreditNotesController::class, 'store'])->middleware(['service-key:credit-notes:write', 'idempotent']);

    Route::get('/documents', [DocumentsController::class, 'index'])->middleware('service-key:documents:read');
    Route::get('/documents/{external_ref}', [DocumentsController::class, 'show'])
        ->where('external_ref', '[^/]+')->middleware('service-key:documents:read');
    Route::get('/documents/{external_ref}/pdf-link', [DocumentsController::class, 'pdfLink'])
        ->where('external_ref', '[^/]+')->middleware('service-key:documents:read');

    // public, HMAC-signed, single document, short-lived
    Route::get('/pdf/{kind}/{id}', [DocumentsController::class, 'pdf'])->where(['kind' => 'invoice|credit-note', 'id' => '[0-9]+'])->middleware('throttle:30,1');
});
