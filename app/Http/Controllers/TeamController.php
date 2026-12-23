<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\Survey;
use App\Models\Task;
use App\Models\User;
use App\Services\Leads;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TeamController extends Controller
{
    public function index(): Response
    {
        $open = Lead::whereNull('closed_at')->toBase()->selectRaw('owner_id, count(*) as total')->groupBy('owner_id')->pluck('total', 'owner_id');

        return Inertia::render('Team', ['people' => User::inCompany()->orderByDesc('active')->orderBy('name')->get()->map(fn ($u) => [
            ...$u->only('id', 'name', 'email', 'phone', 'role', 'active', 'available', 'in_rotation'), 'two_factor' => (bool) $u->two_factor_confirmed_at, 'open_leads' => (int) ($open[$u->id] ?? 0)])]);
    }

    private function rules(?User $user = null): array
    {
        return ['name' => 'required|string|max:120', 'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user?->id)], 'phone' => 'nullable|string|max:20',
            'role' => ['required', Rule::in(User::ROLES)], 'in_rotation' => 'boolean'];
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules());
        $user = User::create([...$data, 'email' => strtolower($data['email']), 'company_id' => app(Tenant::class)->id(), 'password' => Str::random(60)]);

        return back()->with('success', "{$user->name} added. Send them this private link to choose a password. It works for 60 minutes.")->with('link', $this->passwordLink($user));
    }

    private function passwordLink(User $user): string
    {
        return route('password.reset', ['token' => Password::broker()->createToken($user), 'email' => $user->email]);
    }

    public function link(User $user): RedirectResponse
    {
        abort_unless($user->active, 409, 'Switch this account on first.');
        AuditLog::record('password link made', $user);

        return back()->with('success', "New password link for {$user->name}. It works for 60 minutes.")->with('link', $this->passwordLink($user));
    }

    private function keepAnAdmin(User $user): void
    {
        abort_if($user->role === 'admin' && User::inCompany()->where(['role' => 'admin', 'active' => true])->whereKeyNot($user->id)->doesntExist(), 409, 'This is the only active admin.');
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([...$this->rules($user), 'active' => 'boolean']);
        if ($data['role'] !== 'admin') {
            $this->keepAnAdmin($user);
        }
        abort_if(array_key_exists('active', $data) && ! $data['active'] && $user->active, 409, 'Use Switch off, so their work is handed over.');
        $user->update([...$data, 'email' => strtolower($data['email'])]);

        return back()->with('success', 'Saved.');
    }

    /** Hand open work to the chosen people in turn, then switch the account off and end its sessions. */
    public function deactivate(Request $request, User $user): RedirectResponse
    {
        abort_if($user->id === auth()->id(), 409, 'You cannot switch off your own account.');
        $this->keepAnAdmin($user);
        $to = $request->validate(['to' => 'required|array|min:1', 'to.*' => [$this->own('users')->where('active', true), Rule::notIn([$user->id])]])['to'];
        DB::transaction(function () use ($user, $to) {
            Lead::where('owner_id', $user->id)->whereNull('closed_at')->orderBy('id')->get()->each(fn ($lead, $i) => Leads::assign($lead, $to[$i % count($to)]));
            Task::where(['assignee_id' => $user->id, 'status' => 'pending'])->update(['assignee_id' => $to[0]]);
            Survey::where(['surveyor_id' => $user->id, 'status' => 'scheduled'])->update(['surveyor_id' => $to[0]]);
            $user->update(['active' => false, 'in_rotation' => false, 'remember_token' => null]);
            DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        });

        return back()->with('success', "{$user->name} is switched off and their open work is handed over.");
    }

    public function resetTwoFactor(User $user): RedirectResponse
    {
        abort_if($user->id === auth()->id(), 409, 'Change your own two-step login on the Security page.');
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->saveQuietly();
        AuditLog::record('two-step login reset', $user);

        return back()->with('success', "Two-step login is cleared for {$user->name}.");
    }

    public function availability(Request $request): RedirectResponse
    {
        $request->user()->update($request->validate(['available' => 'required|boolean']));

        return back();
    }
}
