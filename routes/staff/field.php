<?php

use App\Http\Controllers as C;
use App\Http\Middleware\RecordOpened;
use Illuminate\Support\Facades\Route;

Route::controller(C\MovingController::class)->group(function () {
    Route::post('jobs/{move}/track-link', 'trackLink');
    Route::put('jobs/{move}/track-link', 'updateTrack');
    Route::post('jobs/{move}/crew-link', 'crewLink');
    Route::post('crew-links/{link}/off', 'switchOff');
    Route::get('feedback', 'feedback');
    Route::get('moving-settings', 'settings')->middleware('can:admin');
    Route::put('moving-settings', 'saveSettings')->middleware('can:admin');
});
Route::controller(C\ProofController::class)->group(function () {
    Route::post('jobs/{move}/proof', 'store');
    Route::get('delivery-proofs/{proof}/pdf', 'pdf');
    Route::post('jobs/{move}/photos', 'addPhotos');
    Route::get('job-photos/{photo}', 'photo')->withoutMiddleware(RecordOpened::class); // one page shows many
    Route::delete('job-photos/{photo}', 'deletePhoto');
});
Route::controller(C\RiskController::class)->group(function () {
    Route::post('jobs/{move}/risk', 'store');
    Route::put('risk-covers/{cover}', 'update');
    Route::post('risk-covers/{cover}/answer', 'answer');
    Route::put('risk-covers/{cover}/policy', 'policy');
    Route::get('risk-covers/{cover}/pdf', 'pdf');
});
Route::controller(C\ClaimController::class)->group(function () {
    Route::get('claims', 'index');
    Route::post('jobs/{move}/claims', 'store');
    Route::get('claims/{claim}', 'show');
    Route::put('claims/{claim}', 'update');
    Route::post('claims/{claim}/status', 'status');
    Route::post('claims/{claim}/photos', 'photos');
});
Route::controller(C\StorageController::class)->group(function () {
    Route::get('warehouse', 'index');
    Route::post('jobs/{move}/stored-goods', 'store');
    Route::put('stored-goods/{goods}', 'update');
    Route::post('stored-goods/{goods}/release', 'release');
    Route::post('storage-bills/{bill}/again', 'again');
});
