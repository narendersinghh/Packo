<?php

namespace Practice;

use App\Services\Smtp;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;

/**
 * Pretend WhatsApp, Razorpay, email, lead sources and AI, to try Packo on your own computer without any accounts.
 * Switched on with PRACTICE=true. It is not part of a live server: Composer installs this folder only for development.
 */
class PracticeProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->isLocal()) {
            throw new \RuntimeException('Practice mode works only on your own computer.');
        }
        // Every request to the outside is answered here. An address that nobody knows is refused, so nothing real is ever called.
        Http::preventStrayRequests();
        Http::fake(fn ($request) => Outside::answer($request));
        $this->app->bind(Smtp::class, Mailbox::class);
        config(['services.pay_link_start' => url('/').'/']);

        $this->loadViewsFrom(__DIR__.'/views', 'practice');
        Route::middleware('web')->group(function () {
            Route::get('practice/pay/{id}', [PracticeController::class, 'pay']);
            Route::post('practice/pay/{id}', [PracticeController::class, 'paid']);
            Route::middleware(['auth', 'can:admin'])->prefix('practice')->group(function () {
                Route::get('/', [PracticeController::class, 'show']);
                Route::post('connect', [PracticeController::class, 'connect']);
                Route::post('whatsapp', [PracticeController::class, 'whatsapp']);
                Route::post('lead', [PracticeController::class, 'lead']);
                Route::get('mail/{id}', [PracticeController::class, 'mail'])->where('id', '[0-9-]+');
                Route::get('mail/{id}/{file}', [PracticeController::class, 'file'])->where(['id' => '[0-9-]+', 'file' => '[0-9]+']);
            });
        });
        Inertia::share('practice', true);
    }
}
