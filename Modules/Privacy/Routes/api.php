<?php

use Illuminate\Support\Facades\Route;
use Modules\Privacy\Http\Controllers\BreachesController;
use Modules\Privacy\Http\Controllers\ConsentsController;
use Modules\Privacy\Http\Controllers\PrincipalsController;
use Modules\Privacy\Http\Controllers\RequestsController;
use Modules\Privacy\Http\Controllers\SettingsController;
use Modules\Privacy\Http\Controllers\TransfersController;

/*
| Loaded by PrivacyServiceProvider under /api/v1/privacy with the same stack as the other company routes
| (auth, mfa, company, tenant, bouncer, read-only-role) plus the licence gate `module:privacy`.
*/
Route::get('/overview', [SettingsController::class, 'overview']);
Route::get('/settings', [SettingsController::class, 'show']);
Route::put('/settings', [SettingsController::class, 'update']);

Route::get('/consents/current', [ConsentsController::class, 'current']);
Route::get('/consents', [ConsentsController::class, 'index']);
Route::post('/consents', [ConsentsController::class, 'store']);

Route::get('/requests', [RequestsController::class, 'index']);
Route::post('/requests', [RequestsController::class, 'store']);
Route::get('/requests/{id}', [RequestsController::class, 'show'])->whereNumber('id');
Route::post('/requests/{id}/start', [RequestsController::class, 'start'])->whereNumber('id');
Route::post('/requests/{id}/extend', [RequestsController::class, 'extend'])->whereNumber('id');
Route::post('/requests/{id}/reject', [RequestsController::class, 'reject'])->whereNumber('id');
Route::post('/requests/{id}/complete', [RequestsController::class, 'complete'])->whereNumber('id');
Route::get('/requests/{id}/export', [RequestsController::class, 'export'])->whereNumber('id');

Route::get('/principals/{type}/{id}/export', [PrincipalsController::class, 'export'])->whereNumber('id')->where('type', 'customer|vendor|user');

Route::get('/breaches', [BreachesController::class, 'index']);
Route::post('/breaches', [BreachesController::class, 'store']);
Route::get('/breaches/{id}', [BreachesController::class, 'show'])->whereNumber('id');
Route::put('/breaches/{id}', [BreachesController::class, 'update'])->whereNumber('id');
Route::post('/breaches/{id}/notify-board', [BreachesController::class, 'notifyBoard'])->whereNumber('id');
Route::post('/breaches/{id}/notify-principals', [BreachesController::class, 'notifyPrincipals'])->whereNumber('id');
Route::post('/breaches/{id}/close', [BreachesController::class, 'close'])->whereNumber('id');

Route::get('/transfers', [TransfersController::class, 'index']);
Route::post('/transfers', [TransfersController::class, 'store']);
Route::put('/transfers/{id}', [TransfersController::class, 'update'])->whereNumber('id');
Route::post('/transfers/{id}/end', [TransfersController::class, 'end'])->whereNumber('id');

Route::get('/retention', [SettingsController::class, 'retentionIndex']);
Route::put('/retention/{category}', [SettingsController::class, 'retentionSet']);
Route::get('/retention/due', [SettingsController::class, 'retentionDue']);
