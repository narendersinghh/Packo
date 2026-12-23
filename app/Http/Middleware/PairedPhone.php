<?php

namespace App\Http\Middleware;

use App\Models\CallDevice;
use App\Models\Company;
use App\Models\User;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/** Lets a paired phone in by its token and sets its person and company. 401 tells the app that it is no longer paired. */
class PairedPhone
{
    public function __construct(private Tenant $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        $device = strlen($token) === 64 ? CallDevice::withoutGlobalScopes()->where('token_hash', hash('sha256', $token))->whereNull('removed_at')->first() : null;
        $user = $device ? User::whereKey($device->user_id)->where(['company_id' => $device->company_id, 'active' => true])->first() : null;
        if (! $user) {
            return response()->json(['message' => 'This phone is not paired.'], 401);
        }
        if (! RateLimiter::attempt("phone:{$device->id}", 60, fn () => true)) {
            return response()->json(['message' => 'Too many requests. Try again in a minute.'], 429, ['Retry-After' => 60]);
        }
        $this->tenant->set(Company::findOrFail($device->company_id));
        auth()->setUser($user);
        if (! $device->last_seen_at || $device->last_seen_at->lt(now()->subMinutes(5))) {
            $device->update(['last_seen_at' => now()]);
        }
        $request->attributes->set('device', $device->setRelation('user', $user));

        return $next($request);
    }
}
