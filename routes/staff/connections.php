<?php

use App\Http\Controllers\ConnectionController;
use Illuminate\Support\Facades\Route;

Route::controller(ConnectionController::class)->prefix('connections')->middleware('can:admin')->group(function () {
    Route::get('/', 'index');
    Route::post('{provider}', 'save');
    Route::post('{provider}/retry', 'retry');
});
