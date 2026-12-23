<?php

use App\Http\Controllers\DeviceController;
use App\Http\Middleware\PairedPhone;
use Illuminate\Support\Facades\Route;

// The Android app that reports calls. See docs/CALL_TRACKER.md.
Route::controller(DeviceController::class)->prefix('device/v1')->group(function () {
    Route::post('pair', 'pair')->middleware('throttle:10,1');
    Route::middleware(PairedPhone::class)->group(function () {
        Route::get('me', 'show');
        Route::post('pause', 'pause');
        Route::delete('pair', 'unpair');
        Route::post('check', 'check');
        Route::get('leads', 'leads');
        Route::post('calls', 'calls');
    });
});
