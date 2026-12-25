<?php

use Illuminate\Support\Facades\Route;
use Modules\AiAssistant\Http\AiController as C;

Route::get('/settings', [C::class, 'settings']);
Route::put('/settings', [C::class, 'updateSettings']);
Route::get('/usage', [C::class, 'usage']);

Route::post('/chat', [C::class, 'chat'])->middleware('throttle:30,1');
Route::post('/extract-bill', [C::class, 'extractBill'])->middleware('throttle:20,1');

Route::get('/proposals', [C::class, 'proposals']);
Route::post('/proposals/{id}/confirm', [C::class, 'confirm'])->whereNumber('id');
Route::post('/proposals/{id}/reject', [C::class, 'reject'])->whereNumber('id');
