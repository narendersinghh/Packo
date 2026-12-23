<?php

use App\Models\CallDevice;
use App\Models\CallHold;
use App\Models\CallPairCode;
use App\Services\CallTags;
use App\Support\EveryCompany;
use Illuminate\Support\Facades\Schedule;

// Tags of new leads are ready before a phone asks. Companies without a phone need none.
Schedule::call(fn () => EveryCompany::run(function () {
    if (CallDevice::whereNull('removed_at')->exists()) {
        for ($i = 0; $i < 10 && ! CallTags::sync(); $i++);
    }
}))->everyTenMinutes()->name('call-tags')->withoutOverlapping(15);

Schedule::call(fn () => EveryCompany::run(function () {
    CallPairCode::where('expires_at', '<', now())->delete();
    CallHold::where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '<', now()))->where(fn ($q) => $q->whereNull('skip_until')->orWhere('skip_until', '<', now()))->delete();
}))->dailyAt('03:30')->name('tidy-calls');
