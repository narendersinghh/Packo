<?php

namespace App\Http\Controllers;

use App\Connections\Provider;
use App\Jobs\HandleHookEvent;
use App\Models\AuditLog;
use App\Models\Connection;
use App\Models\HookEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ConnectionController extends Controller
{
    public function index(): Response
    {
        $saved = Connection::all()->keyBy('provider');
        $failed = HookEvent::where('status', 'failed')->groupBy('connection_id')->selectRaw('connection_id, count(*) as n')->pluck('n', 'connection_id');

        return Inertia::render('Connections/Index', ['providers' => array_values(array_map(function (Provider $p) use ($saved, $failed) {
            $c = $saved[$p::key()] ?? null;
            $secret = array_keys(array_filter($p->fields(), fn ($f) => $f['secret'] ?? false));

            return ['key' => $p::key(), 'label' => $p->label(), 'group' => $p->group(), 'about' => $p->about(), 'steps' => $p->steps(), 'fields' => $p->fields(),
                'values' => (object) array_diff_key($c->config ?? [], array_flip($secret)), 'filled' => array_values(array_filter($secret, fn ($k) => $c?->get($k))),
                'hook' => $p->hasHook(), 'hook_url' => $p->hasHook() ? $c?->hookUrl() : null, 'saved' => (bool) $c, 'failed' => $c ? (int) ($failed[$c->id] ?? 0) : 0,
                ...($c?->only('active', 'last_ok_at', 'last_event_at', 'last_error') ?? ['active' => false])];
        }, Provider::all()))]);
    }

    public function save(Request $request, string $provider): RedirectResponse
    {
        $p = Provider::find($provider);
        $c = Connection::where('provider', $provider)->first();
        $rules = ['active' => 'required|boolean'];
        foreach ($p->fields() as $key => $f) {
            // An empty secret keeps the one saved before.
            $needed = ($f['required'] ?? false) && ! (($f['secret'] ?? false) && $c?->get($key));
            $rules["config.{$key}"] = [$needed ? 'required_if:active,true' : 'nullable', 'string', 'max:5000', ...(isset($f['options']) ? [Rule::in(array_keys($f['options']))] : [])];
        }
        $data = $request->validate($rules, ['config.*.required_if' => 'Fill this in first.']);
        $config = $c->config ?? [];
        foreach ($p->fields() as $key => $f) {
            $value = trim((string) ($data['config'][$key] ?? ''));
            if ($value !== '' || ! ($f['secret'] ?? false)) {
                $config[$key] = $value;
            }
        }
        $c = Connection::updateOrCreate(['provider' => $provider], ['config' => $config, 'active' => $data['active'], 'last_error' => null]);
        AuditLog::record($data['active'] ? 'saved connection' : 'switched off connection', null, null, $p->label());
        if (! $data['active']) {
            return back()->with('success', "{$p->label()} is saved and switched off.");
        }
        try {
            $p->check($c);
        } catch (Throwable $e) {
            $message = $e instanceof \RuntimeException && ! $e instanceof \Illuminate\Http\Client\HttpClientException ? $e->getMessage() : "{$p->label()} did not answer. Check the details and try again.";
            $c->failed($message);

            return back()->with('error', $message);
        }
        $c->worked();

        return back()->with('success', "{$p->label()} is connected.");
    }

    /** Try again what failed, for example after correcting a key. */
    public function retry(string $provider): RedirectResponse
    {
        $c = Connection::where('provider', $provider)->firstOrFail();
        $events = HookEvent::where(['connection_id' => $c->id, 'status' => 'failed'])->latest('id')->limit(500)->pluck('id');
        $events->each(fn ($id) => HandleHookEvent::dispatch($id));

        return back()->with('success', $events->count().' items are being tried again.');
    }
}
