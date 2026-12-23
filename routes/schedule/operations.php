<?php

use App\Services\OperationsReminders;
use App\Support\EveryCompany;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => EveryCompany::run(fn () => OperationsReminders::run()))->dailyAt('07:30')->name('vehicle-paper-reminders')->withoutOverlapping();
