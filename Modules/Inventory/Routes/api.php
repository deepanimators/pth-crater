<?php

use Illuminate\Support\Facades\Route;
use Modules\Inventory\Http\InventoryController as C;

Route::get('/warehouses', [C::class, 'warehouses']);
Route::post('/warehouses', [C::class, 'storeWarehouse']);
Route::put('/warehouses/{id}', [C::class, 'updateWarehouse'])->whereNumber('id');

Route::get('/items', [C::class, 'items']);
Route::post('/items', [C::class, 'storeItem']);
Route::put('/items/{id}', [C::class, 'updateItem'])->whereNumber('id');

Route::get('/movements', [C::class, 'movements']);
Route::post('/movements/receipt', [C::class, 'receipt']);
Route::post('/movements/issue', [C::class, 'issue']);
Route::post('/movements/adjustment', [C::class, 'adjust']);
Route::post('/movements/transfer', [C::class, 'transfer']);
Route::post('/movements/{id}/reverse', [C::class, 'reverse'])->whereNumber('id');

Route::get('/reports/ledger', [C::class, 'ledger']);
Route::get('/reports/valuation', [C::class, 'valuation']);
Route::get('/reports/ageing', [C::class, 'ageing']);
Route::get('/reports/reorder', [C::class, 'reorder']);

Route::get('/settings', [C::class, 'settings']);
Route::put('/settings', [C::class, 'updateSettings']);
Route::post('/documents/resync', [C::class, 'resync']);
