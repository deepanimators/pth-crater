<?php

use Crater\Http\Controllers\V1\Admin\Security\MfaController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/*
| Security routes (A2 MFA, A12 CSP report sink). Loaded by RouteServiceProvider under prefix `api`
| with the `api` middleware group. Path-based throttles (config/security.php) cover mfa/challenge.
*/
Route::prefix('v1')->group(function () {
    Route::middleware('auth:sanctum')->prefix('mfa')->group(function () {
        Route::get('/status', [MfaController::class, 'status']);
        Route::post('/enroll', [MfaController::class, 'enroll']);
        Route::post('/confirm', [MfaController::class, 'confirm']);
        Route::post('/challenge', [MfaController::class, 'challenge']);
        Route::post('/recovery-codes', [MfaController::class, 'regenerateRecoveryCodes']);
        Route::post('/disable', [MfaController::class, 'disable']);
    });

    // Browsers POST CSP violation reports here (no auth, no cookies, tiny body, always 204).
    Route::post('/csp-report', function (Request $request) {
        Log::channel('stderr')->info('csp-report', ['report' => mb_substr($request->getContent(), 0, 2000)]);

        return response()->noContent();
    })->middleware('throttle:30,1');
});
