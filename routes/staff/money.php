<?php

use App\Http\Controllers as C;
use Illuminate\Support\Facades\Route;

Route::controller(C\PayLinkController::class)->middleware('throttle:60,1')->group(function () {
    Route::post('leads/{lead}/pay-links', 'store');
    Route::post('pay-links/{link}/send', 'send');
    Route::post('pay-links/{link}/cancel', 'cancel');
    Route::post('pay-links/{link}/check', 'check');
    Route::post('online-refunds/{refund}/enter', 'refund')->middleware('can:manage');
});

Route::controller(C\EmailController::class)->group(function () {
    Route::post('leads/{lead}/emails', 'send')->middleware('throttle:30,1');
    Route::post('emails/{email}/again', 'again')->middleware('throttle:30,1');
    Route::middleware('can:manage')->group(function () {
        Route::get('email-templates', 'templates');
        Route::post('email-templates', 'saveTemplate');
        Route::delete('email-templates/{template}', 'deleteTemplate');
    });
});

Route::controller(C\ReminderController::class)->group(function () {
    Route::post('leads/{lead}/reminders', 'lead');
    Route::middleware('can:manage')->group(function () {
        Route::get('reminders', 'index');
        Route::post('reminders', 'save');
        Route::post('reminders/hours', 'hours');
        Route::delete('reminders/{rule}', 'destroy');
    });
});

Route::get('money-reports', [C\MoneyReportController::class, 'show']);
Route::get('money-reports/export', [C\MoneyReportController::class, 'export'])->middleware('can:manage');

Route::controller(C\BranchController::class)->group(function () {
    Route::post('leads/{lead}/branch', 'lead');
    Route::middleware('can:admin')->group(function () {
        Route::get('branches', 'index');
        Route::post('branches', 'save');
        Route::delete('branches/{branch}', 'destroy');
        Route::post('branches/people/{user}', 'user');
    });
});

Route::controller(C\RateCardController::class)->prefix('rate-cards')->middleware('can:admin')->group(function () {
    Route::get('/', 'index');
    Route::post('/', 'save');
    Route::delete('{card}', 'destroy');
});

Route::controller(C\CalendarFeedController::class)->prefix('calendar-feed')->group(function () {
    Route::get('/', 'show');
    Route::post('/', 'reset');
    Route::delete('/', 'destroy');
});
