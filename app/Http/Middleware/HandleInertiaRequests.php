<?php

namespace App\Http\Middleware;

use App\Models\Task;
use App\Support\Brand;
use App\Support\India;
use App\Support\Lookups;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function handle(Request $request, Closure $next)
    {
        $response = parent::handle($request, $next);
        // Sign-in and other plain pages must replace the whole page. Inside the app they would open in a small box that does not work.
        if ($request->header('X-Inertia') && $request->isMethod('GET') && $response->isOk() && ! $response->headers->has('X-Inertia') && str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
            $request->session()->reflash();

            return Inertia::location($request->fullUrl());
        }

        return $response;
    }

    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'user' => fn () => ($user = $request->user())
                ? [...$user->only('id', 'name', 'email', 'role', 'available'), 'manage' => $user->seesAll(), 'admin' => $user->isAdmin()] : null,
            'company' => fn () => $request->user() ? ['name' => app(Tenant::class)->company()->name, 'state' => app(Tenant::class)->company()->state_code, 'theme' => Brand::theme(app(Tenant::class)->company())] : null,
            'lookups' => fn () => $request->user() ? Lookups::all() + ['states' => India::STATES] : null,
            'dueTasks' => fn () => $request->user()
                ? Task::where(['assignee_id' => $request->user()->id, 'status' => 'pending'])->where('due_at', '<=', now()->endOfDay())->count() : 0,
            'flash' => fn () => ['success' => $request->session()->get('success'), 'error' => $request->session()->get('error'), 'link' => $request->session()->get('link')],
        ];
    }
}
