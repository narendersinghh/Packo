<?php

use App\Jobs\PullIndiaMart;
use App\Models\Connection;
use App\Support\EveryCompany;
use Illuminate\Support\Facades\Schedule;

// IndiaMART allows one request in 5 minutes for each company.
Schedule::call(fn () => EveryCompany::run(fn () => Connection::for('india-mart')?->get('pull_key') ? PullIndiaMart::dispatch() : null))->everyTenMinutes()->name('pull-indiamart')->withoutOverlapping();
