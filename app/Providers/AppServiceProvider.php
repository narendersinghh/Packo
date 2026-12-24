<?php

namespace App\Providers;

use App\Actions\PasswordActions;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CustomField;
use App\Models\LostReason;
use App\Models\Source;
use App\Models\Stage;
use App\Models\User;
use App\Support\Lookups;
use App\Support\Tenant;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Contracts;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Responses\FailedPasswordResetResponse;
use Laravel\Fortify\Http\Responses\SuccessfulPasswordResetLinkRequestResponse;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Tenant::class);
        if ($this->app->isLocal() && config('app.practice') && class_exists(\Practice\PracticeProvider::class)) {
            $this->app->register(\Practice\PracticeProvider::class);
        }
    }

    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());
        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }

        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(12)->letters()->numbers()->uncompromised()
            : Password::min(12)->letters()->numbers());

        Gate::define('manage', fn (User $user) => $user->seesAll());
        Gate::define('admin', fn (User $user) => $user->isAdmin());

        foreach ([Stage::class, Source::class, LostReason::class, CustomField::class, User::class] as $model) {
            $model::saved(fn ($m) => Lookups::forget($m->company_id));
            $model::deleted(fn ($m) => Lookups::forget($m->company_id));
        }
        Company::saved(fn ($m) => Lookups::forget($m->id));

        $this->signIn();
    }

    private function signIn(): void
    {
        Fortify::loginView('auth.login');
        Fortify::requestPasswordResetLinkView('auth.forgot');
        Fortify::resetPasswordView(fn (Request $request) => view('auth.reset', ['request' => $request]));
        Fortify::twoFactorChallengeView('auth.two-factor');
        Fortify::confirmPasswordView('auth.confirm');
        Fortify::resetUserPasswordsUsing(PasswordActions::class);
        Fortify::updateUserPasswordsUsing(PasswordActions::class);

        // The answer is the same whether or not the email has an account.
        $sent = fn () => new SuccessfulPasswordResetLinkRequestResponse('If this email has an account, a password link is on its way to it.');
        $this->app->bind(Contracts\SuccessfulPasswordResetLinkRequestResponse::class, $sent);
        $this->app->bind(Contracts\FailedPasswordResetLinkRequestResponse::class, $sent);
        $this->app->bind(Contracts\FailedPasswordResetResponse::class, fn ($app, $with) => new FailedPasswordResetResponse($with['status'] === 'passwords.user' ? 'passwords.token' : $with['status']));

        Fortify::authenticateUsing(function (Request $request) {
            $user = User::where('email', $request->string('email')->lower()->value())->first();
            // Hash even when the account does not exist, so response time does not reveal which emails are real.
            $hash = $user->password ?? '$2y$12$'.str_repeat('.', 53);
            $valid = $user ? Hash::check((string) $request->input('password'), $hash) : (password_verify((string) $request->input('password'), $hash) && false);

            return $valid && $user->active ? $user : null;
        });

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by($request->string('email')->lower().'|'.$request->ip()),
            Limit::perMinute(20)->by($request->ip()),
            Limit::perHour(30)->by($request->string('email')->lower()),
        ]);
        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(5)->by($request->session()->get('login.id')));
        RateLimiter::for('hooks', fn (Request $request) => Limit::perMinute(600)->by($request->path()));
        RateLimiter::for('public', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));

        $audit = function (?User $user, string $action) {
            if ($user) {
                app(Tenant::class)->set($user->company);
                AuditLog::record($action, $user);
            }
        };
        Event::listen(Login::class, fn (Login $e) => $audit($e->user, 'signed in'));
        Event::listen(Logout::class, fn (Logout $e) => $audit($e->user, 'signed out'));
        Event::listen(Failed::class, fn (Failed $e) => $audit($e->user ?? User::where('email', $e->credentials['email'] ?? '')->first(), 'sign-in failed'));
    }
}
