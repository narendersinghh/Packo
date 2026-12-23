<?php

use App\Http\Controllers\HookController;
use Illuminate\Support\Facades\Route;

Route::match(['get', 'post'], 'hooks/{provider}/{token}', HookController::class)->where(['provider' => '[a-z0-9-]+', 'token' => '[A-Za-z0-9]{48}'])->middleware('throttle:hooks');
