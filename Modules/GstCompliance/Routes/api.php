<?php

use Illuminate\Support\Facades\Route;
use Modules\GstCompliance\Http\Controllers\CredentialsController;
use Modules\GstCompliance\Http\Controllers\EInvoiceController;
use Modules\GstCompliance\Http\Controllers\EwayBillController;
use Modules\GstCompliance\Http\Controllers\ExportController;
use Modules\GstCompliance\Http\Controllers\Gstr2bController;
use Modules\GstCompliance\Http\Controllers\OutboxController;
use Modules\GstCompliance\Http\Controllers\TdsController;

/*
 * Included from routes/api.php inside the authenticated, company-scoped group, under /gst-compliance with the
 * `module:gst-compliance` middleware. The existing GET /gst/reports/gstr1|gstr3b stays free and unchanged.
 */

Route::get('/credentials', [CredentialsController::class, 'index']);
Route::post('/credentials', [CredentialsController::class, 'store']);
Route::post('/credentials/test', [CredentialsController::class, 'test']);

Route::get('/einvoices', [EInvoiceController::class, 'index']);
Route::get('/einvoices/{invoice}', [EInvoiceController::class, 'show'])->whereNumber('invoice');
Route::post('/einvoices/{invoice}/request', [EInvoiceController::class, 'request'])->whereNumber('invoice');
Route::post('/einvoices/{invoice}/cancel', [EInvoiceController::class, 'cancel'])->whereNumber('invoice');

Route::get('/ewaybills', [EwayBillController::class, 'index']);
Route::post('/ewaybills', [EwayBillController::class, 'store']);
Route::get('/ewaybills/{id}', [EwayBillController::class, 'show'])->whereNumber('id');
Route::post('/ewaybills/{id}/vehicle', [EwayBillController::class, 'vehicle'])->whereNumber('id');
Route::post('/ewaybills/{id}/extend', [EwayBillController::class, 'extend'])->whereNumber('id');
Route::post('/ewaybills/{id}/cancel', [EwayBillController::class, 'cancel'])->whereNumber('id');

Route::post('/gstr2b/import', [Gstr2bController::class, 'import']);
Route::post('/gstr2b/fetch', [Gstr2bController::class, 'fetch']);
Route::get('/gstr2b/report', [Gstr2bController::class, 'report']);
Route::post('/gstr2b/ims', [Gstr2bController::class, 'ims']);

Route::get('/export/{report}', [ExportController::class, 'show'])->where('report', 'gstr1|gstr3b');

Route::post('/tds/deductions', [TdsController::class, 'deduction']);
Route::post('/tds/challans', [TdsController::class, 'challan']);
Route::post('/tds/challans/{challan}/allocate', [TdsController::class, 'allocate'])->whereNumber('challan');
Route::post('/tds/challans/{challan}/verify', [TdsController::class, 'verify'])->whereNumber('challan');
Route::get('/tds/outstanding', [TdsController::class, 'outstanding']);
Route::get('/tds/26q', [TdsController::class, 'form26q']);
Route::get('/tds/16a', [TdsController::class, 'form16a']);

Route::get('/outbox', [OutboxController::class, 'index']);
Route::post('/outbox/run', [OutboxController::class, 'run']);
Route::post('/outbox/{id}/retry', [OutboxController::class, 'retry'])->whereNumber('id');
