<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RequireTwoFactor;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetCompany;
use App\Services\Errors;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            foreach (glob(__DIR__.'/../routes/hooks/*.php') as $file) {
                Route::middleware(SubstituteBindings::class)->group($file);
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->web(append: [SetCompany::class, HandleInertiaRequests::class]);
        // Records in the address are looked up inside the user's company, so the company comes first.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: SetCompany::class);
        $middleware->alias(['two-factor' => RequireTwoFactor::class]);
        $middleware->redirectGuestsTo('/login');
        $middleware->redirectUsersTo('/');
        $middleware->trustProxies(at: array_filter(explode(',', (string) env('TRUSTED_PROXIES', ''))));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->expectsJson() && ! $request->header('X-Inertia'));
        $exceptions->dontReportDuplicates();
        $exceptions->report(function (Throwable $e): void {
            Errors::capture($e);
        });
        // Refused actions inside the app come back as a message on the same page.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            if ($request->header('X-Inertia') && ! $request->isMethod('GET') && in_array($response->getStatusCode(), [403, 409, 419, 429, ...(config('app.debug') ? [] : [500])], true)) {
                $message = match ($response->getStatusCode()) {
                    419 => 'The page was open for too long. Please try again.', 429 => 'Too many tries. Wait a minute and try again.',
                    500 => 'Something went wrong. It has been recorded so that it can be fixed. Please check whether your change was saved.',
                    default => $e->getMessage() && $e->getMessage() !== 'This action is unauthorized.' ? $e->getMessage() : 'You do not have permission to do this.',
                };

                // As an error too, because a form closes and forgets what was typed when no error comes back.
                return back(303)->with('error', $message)->withErrors(['action' => $message]);
            }

            // A page that cannot open says so inside the app, with the menu still there.
            if ($request->header('X-Inertia') && in_array($status = $response->getStatusCode(), [403, 404, ...(config('app.debug') ? [] : [500])], true)) {
                try {
                    return Inertia::render('Problem', ['status' => $status])->toResponse($request)->setStatusCode($status);
                } catch (Throwable) {
                    return $response;
                }
            }

            return $response;
        });
    })->create();
