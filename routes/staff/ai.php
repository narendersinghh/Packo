<?php

use App\Http\Controllers\AiController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\BotController;
use App\Http\Controllers\SuggestedReplyController;
use Illuminate\Support\Facades\Route;

Route::controller(AiController::class)->prefix('ai')->middleware('can:manage')->group(function () {
    Route::get('/', 'agent');
    Route::post('agent', 'saveAgent')->middleware('can:admin');
    Route::get('log', 'log');
    Route::get('usage', 'usage');
});

Route::controller(BotController::class)->prefix('bots')->middleware('can:manage')->group(function () {
    Route::get('/', 'index');
    Route::post('/', 'store');
    Route::post('check', 'check');
    Route::post('test', 'test');
    Route::get('{bot}', 'show')->whereNumber('bot');
    Route::put('{bot}', 'update')->whereNumber('bot');
    Route::post('{bot}/active', 'active')->whereNumber('bot');
    Route::delete('{bot}', 'destroy')->whereNumber('bot');
});

Route::controller(SuggestedReplyController::class)->prefix('replies')->group(function () {
    Route::get('/', 'index');
    Route::post('{turn}/send', 'send');
    Route::post('{turn}/dismiss', 'dismiss');
});

Route::controller(AssistantController::class)->group(function () {
    Route::get('assistant', 'show');
    Route::post('assistant', 'ask')->middleware('throttle:15,1');
    Route::delete('assistant', 'clear');
    Route::post('assistant/actions/{action}', 'carryOut')->middleware('throttle:60,1');
    Route::post('assistant/actions/{action}/dismiss', 'dismiss');
    Route::post('leads/{lead}/ai-summary', 'summary')->middleware('throttle:15,1');
});
