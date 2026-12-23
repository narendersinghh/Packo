<?php

use App\Models\PayLink;
use App\Services\Mailer;
use App\Services\PayLinks;
use App\Services\Reminders;
use App\Support\EveryCompany;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => EveryCompany::run(Reminders::run(...)))->everyFifteenMinutes()->name('payment-reminders')->withoutOverlapping(60);
Schedule::call(fn () => EveryCompany::run(Mailer::tidy(...)))->everyTenMinutes()->name('tidy-emails')->withoutOverlapping(30);

// Razorpay stops calling after a day of failures, so open links are also asked about, the longest unchecked first.
Schedule::call(fn () => EveryCompany::run(function () {
    PayLink::where('status', 'creating')->where('updated_at', '<', now()->subHour())->update(['status' => 'failed', 'note' => 'Making this link was interrupted.']);
    foreach (PayLinks::connected() ? PayLink::where('status', 'open')->where('updated_at', '<', now()->subHours(3))->orderBy('updated_at')->limit(50)->get() : [] as $link) {
        rescue(fn () => PayLinks::sync($link));
        PayLinks::check($link->lead_id);
    }
}))->hourlyAt(25)->name('check-payment-links')->withoutOverlapping(60);
