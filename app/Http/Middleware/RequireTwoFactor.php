<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Admins and managers can reach all customer data, so they must use two-step login. */
class RequireTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (config('packo.require_two_factor') && $user->seesAll() && ! $user->two_factor_confirmed_at) {
            return redirect('/security')->with('error', 'Set up two-step login to continue.');
        }

        return $next($request);
    }
}
