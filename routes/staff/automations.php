<?php

use App\Http\Controllers\AutomationController;
use Illuminate\Support\Facades\Route;

Route::controller(AutomationController::class)->prefix('automations')->middleware('can:manage')->group(function () {
    Route::get('/', 'index');
    Route::get('new', 'edit');
    Route::post('/', 'save');
    Route::post('examples/{key}', 'example')->where('key', '[a-z]+');
    Route::get('runs', 'runs');
    Route::post('runs/{run}/stop', 'stop')->whereNumber('run');
    Route::get('{automation}', 'edit')->whereNumber('automation');
    Route::put('{automation}', 'save')->whereNumber('automation');
    Route::post('{automation}/active', 'active')->whereNumber('automation');
    Route::delete('{automation}', 'destroy')->whereNumber('automation');
});
