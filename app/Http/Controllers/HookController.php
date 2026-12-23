<?php

namespace App\Http\Controllers;

use App\Jobs\HandleHookEvent;
use App\Models\Company;
use App\Models\Connection;
use App\Models\HookEvent;
use App\Support\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The address that outside services call. It saves what arrives, answers at once, and handles it afterwards. */
class HookController extends Controller
{
    public function __invoke(Request $request, string $provider, string $token): Response
    {
        $c = Connection::withoutGlobalScopes()->where(['hook_hash' => hash('sha256', $token), 'provider' => $provider])->first();
        abort_unless($c, 404);
        app(Tenant::class)->set(Company::findOrFail($c->company_id));
        if ($request->isMethod('GET') && ! $c->provider()->usesGet()) {
            return $c->provider()->challenge($request, $c);
        }
        abort_unless($c->active, 404);
        abort_unless($c->provider()->authentic($request, $c), 401);
        foreach ($c->provider()->events($request, $c) as [$id, $payload]) {
            try {
                $event = HookEvent::create(['connection_id' => $c->id, 'event_id' => $id === null ? null : mb_substr((string) $id, 0, 190), 'payload' => $payload]);
                HandleHookEvent::dispatch($event->id);
            } catch (UniqueConstraintViolationException) {
                // The service sent the same event again.
            }
        }
        $c->update(['last_event_at' => now()]);

        return $c->provider()->reply();
    }
}
