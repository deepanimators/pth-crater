<?php

use Illuminate\Support\Facades\Route;
use Modules\PaymentLinks\Http\PublicPaymentController;

// Included from routes/api.php OUTSIDE the auth group (prefix api/v1). Tenant = owner of the link / webhook key.
Route::get('/pay/{token}', [PublicPaymentController::class, 'pay'])->middleware([\Illuminate\Routing\Middleware\ValidateSignature::class, 'throttle:60,1'])->name('payment-links.pay');
Route::post('/webhooks/payment-links/{key}', [PublicPaymentController::class, 'webhook'])->middleware('throttle:120,1');
