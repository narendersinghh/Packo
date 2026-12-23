<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SecurityController extends Controller
{
    public function show(Request $request): Response
    {
        $user = $request->user();
        $confirmed = (time() - $request->session()->get('auth.password_confirmed_at', 0)) < config('auth.password_timeout', 10800);
        $pending = $user->two_factor_secret && ! $user->two_factor_confirmed_at;

        return Inertia::render('Security', [
            'twoFactor' => $user->two_factor_confirmed_at ? 'on' : ($pending ? 'pending' : 'off'),
            'confirmed' => $confirmed, 'required' => config('packo.require_two_factor') && $user->seesAll(),
            // The secret is shown only while setting up, and only after the password was typed again.
            'setup' => $confirmed && $pending ? ['qr' => 'data:image/svg+xml;base64,'.base64_encode($user->twoFactorQrCodeSvg()), 'key' => decrypt($user->two_factor_secret)] : null,
            'recovery' => $confirmed && $user->two_factor_confirmed_at && $request->boolean('codes') ? $user->recoveryCodes() : null,
            'sessions' => config('session.driver') === 'database' ? DB::table(config('session.table'))->where('user_id', $user->id)->orderByDesc('last_activity')->limit(20)->get(['id', 'ip_address', 'user_agent', 'last_activity'])
                ->map(fn ($s) => ['ip' => $s->ip_address, 'agent' => $s->user_agent, 'at' => date('c', $s->last_activity), 'current' => $s->id === $request->session()->getId()]) : [],
        ]);
    }

    public function endSessions(Request $request): RedirectResponse
    {
        DB::table(config('session.table'))->where('user_id', $request->user()->id)->where('id', '!=', $request->session()->getId())->delete();
        $request->user()->forceFill(['remember_token' => null])->saveQuietly();
        AuditLog::record('signed out other devices', $request->user());

        return back()->with('success', 'Other devices are signed out.');
    }
}
