<?php

use App\Services\AutomationRunner;
use App\Support\EveryCompany;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => EveryCompany::run(fn () => AutomationRunner::tick()))->everyMinute()->name('automations')->withoutOverlapping(10);
