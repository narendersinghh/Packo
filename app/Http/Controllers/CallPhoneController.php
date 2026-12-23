<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\CallDevice;
use App\Models\CallPairCode;
use App\Support\CallConsent;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Phones that report calls: pair, list and remove. */
class CallPhoneController extends Controller
{
    /** No letters or digits that look alike. */
    private const LETTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function index(Request $request): Response
    {
        $user = $request->user();
        $phones = fn ($q) => $q->with('user:id,name')->withCount(['calls'])->whereNull('removed_at')->latest('id')->limit(300)->get()
            ->map(fn (CallDevice $d) => [...$d->only('id', 'name', 'app_version', 'consent_version', 'consent_at', 'paused_at', 'last_seen_at'), 'person' => $d->user->name, 'calls' => $d->calls_count]);

        return Inertia::render('Calls/Phones', [
            'mine' => $phones(CallDevice::where('user_id', $user->id)), 'team' => $user->isAdmin() ? $phones(CallDevice::where('user_id', '!=', $user->id)) : null,
            'consent' => ['version' => CallConsent::current(), 'texts' => CallConsent::TEXTS],
        ]);
    }

    /** A code that works once, for ten minutes. A new code replaces the old one. */
    public function code(Request $request): JsonResponse
    {
        $code = implode('', array_map(fn () => self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)], range(1, 8)));
        CallPairCode::updateOrCreate(['user_id' => $request->user()->id], ['code_hash' => hash('sha256', $code), 'expires_at' => now()->addMinutes(10)]);
        AuditLog::record('made a code to pair a phone', $request->user());
        $server = rtrim(url('/'), '/');
        $link = 'packo-calls://pair?'.http_build_query(['server' => $server, 'code' => $code], '', '&', PHP_QUERY_RFC3986);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(240, 2), new SvgImageBackEnd)))->writeString($link);

        return response()->json(['code' => substr($code, 0, 4).' '.substr($code, 4), 'server' => $server, 'link' => $link, 'qr' => 'data:image/svg+xml;base64,'.base64_encode($svg), 'minutes' => 10]);
    }

    /** People remove their own phones; an admin can remove any. */
    public function destroy(Request $request, CallDevice $device): RedirectResponse
    {
        abort_unless($device->user_id === $request->user()->id || $request->user()->isAdmin(), 403);
        if (! $device->removed_at) {
            $device->update(['removed_at' => now(), 'removed_by' => $request->user()->id]);
            AuditLog::record('removed a phone', $device);
        }

        return back()->with('success', 'Phone removed. It can no longer send calls.');
    }
}
