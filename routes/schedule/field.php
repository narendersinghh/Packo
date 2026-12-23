<?php

use App\Services\StorageBilling;
use App\Support\EveryCompany;
use Illuminate\Support\Facades\Schedule;

// The unique month in storage_bills stops doubles, so running late or twice does no harm.
Schedule::call(fn () => EveryCompany::run(fn () => StorageBilling::run()))->dailyAt('06:10')->name('storage-invoices')->withoutOverlapping();
