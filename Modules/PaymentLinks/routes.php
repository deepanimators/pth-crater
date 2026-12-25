<?php

use Illuminate\Support\Facades\Route;
use Modules\PaymentLinks\Http\PaymentLinksController;

// Included from routes/api.php inside the authenticated `company` group (prefix api/v1).
Route::prefix('/payment-links')->middleware('module:payment-links')->group(function () {
    Route::get('/settings', [PaymentLinksController::class, 'settings']);
    Route::put('/settings', [PaymentLinksController::class, 'saveSettings']);
    Route::get('/', [PaymentLinksController::class, 'index']);
    Route::post('/invoices/{invoice}', [PaymentLinksController::class, 'store'])->whereNumber('invoice');
    Route::get('/{link}', [PaymentLinksController::class, 'show'])->whereNumber('link');
    Route::post('/{link}/cancel', [PaymentLinksController::class, 'cancel'])->whereNumber('link');
});
