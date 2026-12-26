<?php

use Illuminate\Support\Facades\Route;
use Modules\TallyImport\Http\TallyImportController;

// Included from routes/api.php inside the authenticated `company` group (prefix api/v1).
Route::prefix('/tally-import')->middleware('module:tally-import')->group(function () {
    Route::get('/batches', [TallyImportController::class, 'index']);
    Route::post('/batches', [TallyImportController::class, 'store']);
    Route::get('/batches/{batch}', [TallyImportController::class, 'show'])->whereNumber('batch');
    Route::post('/batches/{batch}/chunks', [TallyImportController::class, 'chunk'])->whereNumber('batch');
    Route::post('/batches/{batch}/parse', [TallyImportController::class, 'parse'])->whereNumber('batch');
    Route::put('/batches/{batch}/mapping', [TallyImportController::class, 'mapping'])->whereNumber('batch');
    Route::post('/batches/{batch}/dry-run', [TallyImportController::class, 'dryRun'])->whereNumber('batch');
    Route::post('/batches/{batch}/run', [TallyImportController::class, 'run'])->whereNumber('batch');
    Route::get('/batches/{batch}/tie-out', [TallyImportController::class, 'tieOut'])->whereNumber('batch');
    Route::get('/batches/{batch}/errors', [TallyImportController::class, 'errors'])->whereNumber('batch');
});
