<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RequireTwoFactor;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetCompany;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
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
        // Refused actions inside the app come back as a message on the same page.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            if ($request->header('X-Inertia') && ! $request->isMethod('GET') && in_array($response->getStatusCode(), [403, 409, 419, 429], true)) {
                return back(303)->with('error', match ($response->getStatusCode()) {
                    419 => 'The page was open for too long. Please try again.', 429 => 'Too many tries. Wait a minute and try again.',
                    default => $e->getMessage() && $e->getMessage() !== 'This action is unauthorized.' ? $e->getMessage() : 'You do not have permission to do this.',
                });
            }

            return $response;
        });
    })->create();
