<?php

use App\Http\Controllers\CrewController;
use App\Http\Controllers\TrackingController;
use App\Http\Middleware\PrivatePage;
use Illuminate\Support\Facades\Route;

Route::middleware([PrivatePage::class, 'throttle:public'])->controller(TrackingController::class)->prefix('track/{token}')->where(['token' => '[A-Za-z0-9]{48}'])->group(function () {
    Route::get('/', 'show')->name('track');
    Route::get('open/{kind}/{id}', 'document')->whereNumber('id');
    Route::post('risk', 'risk');
    Route::post('claim', 'claim');
    Route::post('feedback', 'feedback');
});

// Phones on one mobile network often share an address, and a crew sends many small updates, so this limit is higher.
Route::middleware([PrivatePage::class, 'throttle:240,1,crew'])->controller(CrewController::class)->prefix('crew/{token}')->where(['token' => '[A-Za-z0-9]{48}'])->group(function () {
    Route::get('/', 'show')->name('crew');
    Route::post('pin', 'pin')->middleware('throttle:20,1,crew-pin');
    Route::get('ready', 'ready');
    Route::post('out', 'out');
    Route::post('status', 'status');
    Route::post('packages', 'packages');
    Route::post('photos', 'photo');
    Route::post('problem', 'problem');
    Route::post('proof', 'proof');
});
