<?php

use App\Http\Controllers\InboxController;
use App\Http\Controllers\WaCampaignController;
use App\Http\Controllers\WaReportController;
use App\Http\Controllers\WaTemplateController;
use Illuminate\Support\Facades\Route;

Route::get('inbox/report', WaReportController::class);
Route::controller(InboxController::class)->prefix('inbox')->group(function () {
    Route::get('pulse', 'pulse');
    Route::get('templates', 'templates');
    Route::get('media/{id}', 'file')->whereNumber('id');
    Route::post('messages/{message}/again', 'again');
    Route::middleware('can:manage')->group(function () {
        Route::post('replies', 'saveReply');
        Route::delete('replies/{reply}', 'deleteReply');
        Route::post('{chat}/assign', 'assign')->whereNumber('chat');
    });
    Route::get('{chat?}', 'index')->whereNumber('chat');
    Route::whereNumber('chat')->group(function () {
        Route::get('{chat}/older', 'older');
        Route::post('{chat}/read', 'read');
        Route::post('{chat}/messages', 'send');
        Route::post('{chat}/template', 'template');
        Route::post('{chat}/mode', 'mode');
        Route::post('{chat}/link', 'link');
        Route::post('{chat}/ask-number', 'askNumber');
    });
});
Route::post('leads/{lead}/whatsapp', [InboxController::class, 'start']);

Route::middleware('can:manage')->prefix('campaigns')->group(function () {
    Route::controller(WaTemplateController::class)->prefix('templates')->group(function () {
        Route::get('/', 'index');
        Route::post('sync', 'sync');
        Route::post('{template}', 'update');
    });
    Route::controller(WaCampaignController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::get('new', 'create');
        Route::post('prices', 'prices')->middleware('can:admin');
        Route::get('{campaign}', 'show');
        Route::get('{campaign}/edit', 'edit');
        Route::put('{campaign}', 'update');
        Route::delete('{campaign}', 'destroy');
        Route::post('{campaign}/start', 'start');
        Route::post('{campaign}/pause', 'pause');
        Route::post('{campaign}/stop', 'stop');
        Route::post('{campaign}/retry', 'retry');
        Route::post('{campaign}/recipients/{recipient}', 'recipient');
    });
});
