<?php

use App\Http\Controllers\PublicFormController;
use Illuminate\Support\Facades\Route;

// Here and not in routes/open, because a form inside another website has no session. The controller checks its own sealed ticket.
Route::controller(PublicFormController::class)->prefix('f/{token}')->where(['token' => '[A-Za-z0-9]{24}'])->group(function () {
    Route::get('/', 'show')->middleware('throttle:60,1,form-page');
    Route::post('/', 'send')->middleware(['throttle:10,1,form-minute', 'throttle:60,1440,form-day']);
});
