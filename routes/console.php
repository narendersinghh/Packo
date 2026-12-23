<?php

use App\Jobs\HandleHookEvent;
use App\Models\HookEvent;
use App\Support\EveryCompany;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => EveryCompany::run(fn () => HookEvent::where('created_at', '<', now()->subDays(60))->limit(5000)->delete()))->dailyAt('03:40')->name('forget-old-events');
// Events that were saved just before the program stopped. The service takes them for delivered, so nobody sends them again. Handling one twice does no harm.
Schedule::call(fn () => EveryCompany::run(fn () => HookEvent::where('status', 'new')->whereBetween('created_at', [now()->subDays(2), now()->subMinutes(20)])->orderBy('id')->limit(500)->pluck('id')->each(fn ($id) => HandleHookEvent::dispatch($id))))
    ->hourlyAt(40)->name('lost-events')->withoutOverlapping(30);
// Not Schedule::command(): that starts another program, which the server's PHP settings do not allow.
Schedule::call(fn () => Artisan::call('queue:prune-failed', ['--hours' => 720]))->dailyAt('03:50')->name('forget-old-failed-jobs');

foreach (glob(__DIR__.'/schedule/*.php') as $file) {
    require $file;
}
