<?php

use Illuminate\Support\Facades\Route;
use Modules\Approvals\Http\ApprovalsController;

// Included from routes/api.php inside the authenticated `company` group (prefix api/v1).
Route::prefix('/approvals')->middleware('module:approvals')->group(function () {
    Route::get('/rules', [ApprovalsController::class, 'rules']);
    Route::post('/rules', [ApprovalsController::class, 'storeRule']);
    Route::put('/rules/{rule}', [ApprovalsController::class, 'updateRule'])->whereNumber('rule');
    Route::delete('/rules/{rule}', [ApprovalsController::class, 'destroyRule'])->whereNumber('rule');

    Route::get('/requests', [ApprovalsController::class, 'requests']);
    Route::post('/requests', [ApprovalsController::class, 'submitDocument']);
    Route::get('/requests/{id}', [ApprovalsController::class, 'showRequest'])->whereNumber('id');
    Route::post('/requests/{id}/approve', [ApprovalsController::class, 'approve'])->whereNumber('id');
    Route::post('/requests/{id}/reject', [ApprovalsController::class, 'reject'])->whereNumber('id');
    Route::post('/requests/{id}/comments', [ApprovalsController::class, 'comment'])->whereNumber('id');
    Route::post('/requests/{id}/cancel', [ApprovalsController::class, 'cancel'])->whereNumber('id');

    Route::get('/delegations', [ApprovalsController::class, 'delegations']);
    Route::post('/delegations', [ApprovalsController::class, 'storeDelegation']);
    Route::delete('/delegations/{id}', [ApprovalsController::class, 'destroyDelegation'])->whereNumber('id');
});
