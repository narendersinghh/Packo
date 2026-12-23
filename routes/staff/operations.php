<?php

use App\Http\Controllers as C;
use Illuminate\Support\Facades\Route;

// Everyone, for the jobs they may see.
Route::controller(C\AssignmentController::class)->group(function () {
    Route::get('dispatch', 'board');
    Route::get('jobs/{move}/assignment', 'options');
    Route::post('jobs/{move}/assignment/check', 'check');
    Route::put('jobs/{move}/assignment', 'save');
    Route::get('jobs/{move}/loading-slip/pdf', 'loadingSlip');
    Route::get('job-vehicles/{jobVehicle}/hire-slip/pdf', 'hireSlip')->middleware('can:manage');
});
Route::controller(C\ConditionController::class)->group(function () {
    Route::post('jobs/{move}/condition', 'store');
    Route::get('condition/{report}', 'show');
    Route::put('condition/{report}', 'update');
    Route::delete('condition/{report}', 'destroy');
    Route::get('condition/{report}/pdf', 'pdf');
    Route::put('condition/{report}/{stage}', 'stage')->whereIn('stage', ['pickup', 'delivery']);
    Route::post('condition/{report}/{stage}/photos', 'photos')->whereIn('stage', ['pickup', 'delivery']);
    Route::get('condition-photos/{id}', 'photo')->whereNumber('id');
    Route::delete('condition-photos/{photo}', 'deletePhoto');
});
Route::controller(C\TripController::class)->group(function () {
    Route::post('jobs/{move}/expenses', 'store');
    Route::get('expenses/{expense}/bill', 'bill');
    Route::post('expenses/{expense}/cancel', 'cancel');
});
Route::post('jobs/{move}/materials', [C\MaterialController::class, 'forJob']);

// Costs, day rates, vendors and profit.
Route::middleware('can:manage')->group(function () {
    Route::controller(C\FleetController::class)->group(function () {
        Route::get('vehicles', 'vehicles');
        Route::post('vehicles', 'storeVehicle');
        Route::put('vehicles/reminder', 'reminder');
        Route::put('vehicles/{vehicle}', 'updateVehicle');
        Route::delete('vehicles/{vehicle}', 'deleteVehicle');
        Route::post('vehicles/{vehicle}/documents/{kind}', 'saveDocument');
        Route::get('vehicles/{vehicle}/documents/{kind}', 'document');
        Route::get('workers', 'workers');
        Route::post('workers', 'storeWorker');
        Route::put('workers/{worker}', 'updateWorker');
        Route::delete('workers/{worker}', 'deleteWorker');
    });
    Route::controller(C\VendorController::class)->group(function () {
        Route::get('vendors', 'index');
        Route::post('vendors', 'store');
        Route::get('vendors/{vendor}', 'show');
        Route::put('vendors/{vendor}', 'update');
        Route::delete('vendors/{vendor}', 'destroy');
        Route::post('vendors/{vendor}/charges', 'charge');
        Route::post('vendors/{vendor}/payments', 'pay');
        Route::post('vendor-charges/{charge}/cancel', 'cancelCharge');
        Route::post('vendor-payments/{payment}/cancel', 'cancelPayment');
    });
    Route::controller(C\TripController::class)->group(function () {
        Route::get('expenses', 'index');
        Route::put('expenses/limit', 'limit');
        Route::post('expenses/{expense}/decide', 'decide');
        Route::post('jobs/{move}/advances', 'advance');
        Route::post('advances/{advance}/cancel', 'cancelAdvance');
        Route::post('jobs/{move}/settlements', 'settle');
        Route::delete('settlements/{settlement}', 'undo');
    });
    Route::controller(C\MaterialController::class)->prefix('materials')->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::post('usual', 'usual');
        Route::get('{item}', 'show');
        Route::put('{item}', 'update');
        Route::post('{item}/purchases', 'buy');
        Route::post('{item}/count', 'count');
        Route::post('entries/{entry}/cancel', 'cancel');
    });
    Route::get('profit', C\ProfitController::class);
});
