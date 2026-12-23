<?php

use App\Http\Controllers\CalendarFeedController;
use App\Http\Controllers\PublicQuotationController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:public')->where(['token' => '[A-Za-z0-9]{48}'])->group(function () {
    // A link, not a form: browsers do not let a form on our page lead to Razorpay.
    Route::get('q/{token}/pay', [PublicQuotationController::class, 'pay']);
    Route::get('feed/{token}.ics', [CalendarFeedController::class, 'feed'])->name('calendar.feed');
});
