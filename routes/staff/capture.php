<?php

use App\Http\Controllers\AdReportController;
use App\Http\Controllers\CapturedController;
use App\Http\Controllers\WebFormController;
use Illuminate\Support\Facades\Route;

Route::prefix('captured')->middleware('can:manage')->group(function () {
    Route::get('/', [CapturedController::class, 'index']);
    Route::get('sheet', [CapturedController::class, 'sheet'])->middleware('can:admin');
    Route::get('forms', [WebFormController::class, 'index']);
    Route::post('forms', [WebFormController::class, 'save']);
    Route::post('forms/{form}', [WebFormController::class, 'save'])->whereNumber('form');
    Route::delete('forms/{form}', [WebFormController::class, 'destroy'])->whereNumber('form');
    Route::post('{captured}/retry', [CapturedController::class, 'retry'])->whereNumber('captured');
});
Route::get('ad-report', [AdReportController::class, 'show']);
Route::post('ad-report/name', [AdReportController::class, 'name'])->middleware('can:manage');
