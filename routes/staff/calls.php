<?php

use App\Http\Controllers as C;
use Illuminate\Support\Facades\Route;

Route::prefix('calls')->group(function () {
    Route::controller(C\CallListController::class)->prefix('lists')->middleware('can:manage')->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::post('preview', 'preview');
        Route::get('{list}', 'show');
        Route::put('{list}', 'update');
        Route::post('{list}/share', 'share');
        Route::delete('{list}', 'destroy');
    });
    Route::controller(C\CallPhoneController::class)->prefix('phones')->group(function () {
        Route::get('/', 'index');
        Route::post('code', 'code')->middleware('throttle:10,1');
        Route::delete('{device}', 'destroy');
    });
    Route::controller(C\CallController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('next', 'next');
        Route::post('stop', 'stop');
        Route::post('{lead}/dial', 'dial');
        Route::post('{lead}/result', 'result');
        Route::post('{lead}/skip', 'skip');
    });
});
Route::get('reports/calls', C\CallReportController::class);
Route::post('reports/calls/leaderboard', [C\CallReportController::class, 'visibility'])->middleware('can:admin');
