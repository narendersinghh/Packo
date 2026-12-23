<?php

namespace App\Http\Controllers;

use App\Models\Claim;
use App\Models\DeliveryProof;
use App\Models\JobPhoto;
use App\Models\MoveLink;
use App\Models\PackingItem;
use App\Services\JobClaims;
use App\Services\JobPhotos;
use App\Services\Moving;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The phone page of the driver or supervisor: one job, on its own days, with a private link and a PIN.
 * resources/js/field.ts keeps everything on the phone until it is sent, so each address here must accept the same thing twice.
 */
class CrewController extends Controller
{
    /** The crew only moves a job forward. "Delivered" comes from the signed delivery proof. */
    private const STEPS = ['booked', 'packing', 'loaded', 'in_transit'];

    private function closed(MoveLink $link, string $title, string $text): never
    {
        throw new HttpResponseException(request()->expectsJson() ? response()->json(['message' => "{$title}. {$text}"], 410)
            : response()->view('public.closed', ['company' => $link->company, 'title' => $title, 'text' => $text], 410));
    }

    private function find(string $token): MoveLink
    {
        $link = MoveLink::open($token, 'crew');
        match ($link->state()) {
            'early' => $this->closed($link, 'Not open yet', 'This link opens on '.$link->window()[0]->format('d M Y').'.'),
            'ended' => $this->closed($link, 'This link has ended', 'Ask the office for a new one.'),
            default => null,
        };

        return $link;
    }

    private function hasPin(Request $request, MoveLink $link): bool
    {
        return hash_equals($link->pass(), (string) $request->cookie("crew_{$link->id}"));
    }

    private function work(Request $request, string $token): MoveLink
    {
        $link = $this->find($token);
        if (! $this->hasPin($request, $link)) {
            throw new HttpResponseException($request->expectsJson() ? response()->json(['message' => 'Enter the PIN again.'], 401) : redirect()->route('crew', $token));
        }

        return $link;
    }

    private function done(Request $request, string $token): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() ? response()->json(['ok' => true]) : redirect()->route('crew', $token);
    }

    private function by(MoveLink $link): string
    {
        return $link->person ?: 'Crew';
    }

    private function signed(MoveLink $link): bool
    {
        return DeliveryProof::where('move_id', $link->move_id)->exists();
    }

    public function show(Request $request, string $token): Response
    {
        $link = $this->find($token);
        if (! $this->hasPin($request, $link)) {
            return response()->view('public.pin', ['company' => $link->company, 'token' => $token]);
        }
        $link->opened();
        $move = $link->move->load('packingItems');
        $at = array_search($move->status, self::STEPS, true);

        return response()->view('public.crew', [
            'company' => $link->company, 'token' => $token, 'link' => $link, 'move' => $move, 'lead' => $move->lead,
            'next' => $at === false ? null : (self::STEPS[$at + 1] ?? null), 'proof' => DeliveryProof::where('move_id', $move->id)->first(),
            'photos' => JobPhoto::where('move_id', $move->id)->selectRaw('stage, count(*) as n')->groupBy('stage')->pluck('n', 'stage'),
            'claims' => Claim::where('move_id', $move->id)->oldest('id')->get(['number', 'items']),
        ]);
    }

    public function pin(Request $request, string $token): RedirectResponse
    {
        $link = $this->find($token);
        $pin = $request->validate(['pin' => 'required|digits:4'], ['pin.*' => 'The PIN has 4 digits.'])['pin'];
        $result = $link->tryPin($pin);
        if ($result !== 'ok') {
            return redirect()->route('crew', $token)->withErrors(['pin' => match ($result) {
                'locked' => 'Too many wrong PINs. Wait 15 minutes and try again.', 'off' => 'This link is switched off. Ask the office for a new one.', default => 'This PIN is not right.'
            }]);
        }

        return redirect()->route('crew', $token)->withCookie(cookie("crew_{$link->id}", $link->pass(), 60 * 24, "/crew/{$token}", null, $request->isSecure(), true, false, 'lax'));
    }

    /** Tells a page that was offline for long whether the PIN is still valid, and gives it fresh form protection. */
    public function ready(Request $request, string $token): JsonResponse
    {
        return response()->json(['open' => $this->hasPin($request, $this->find($token)), 'csrf' => csrf_token()]);
    }

    public function out(Request $request, string $token): RedirectResponse
    {
        $link = MoveLink::open($token, 'crew');

        return redirect()->route('crew', $token)->withoutCookie("crew_{$link->id}", "/crew/{$token}");
    }

    public function status(Request $request, string $token): JsonResponse|RedirectResponse
    {
        $link = $this->work($request, $token);
        $to = $request->validate(['status' => ['required', Rule::in(array_slice(self::STEPS, 1))]])['status'];
        $now = array_search($link->move->status, self::STEPS, true);
        // Already there, or further: the same tap arrived twice, or the office was faster.
        if ($now !== false && $now < array_search($to, self::STEPS, true)) {
            Moving::setStatus($link->move, $to, $this->by($link));
        }

        return $this->done($request, $token);
    }

    public function packages(Request $request, string $token): JsonResponse|RedirectResponse
    {
        $link = $this->work($request, $token);
        abort_if($this->signed($link), 409, 'The delivery is already signed, so the packages are locked.');
        $items = $request->validate(['items' => 'required|array|max:500', 'items.*.loaded' => 'sometimes|boolean', 'items.*.delivered' => 'sometimes|boolean'])['items'] ?? [];
        DB::transaction(function () use ($link, $items) {
            foreach (PackingItem::where('move_id', $link->move_id)->whereIn('id', array_filter(array_keys($items), 'is_int'))->lockForUpdate()->get() as $row) {
                $row->update(collect($items[$row->id])->only('loaded', 'delivered')->all());
            }
        });

        return $this->done($request, $token);
    }

    public function photo(Request $request, string $token): JsonResponse|RedirectResponse
    {
        $link = $this->work($request, $token);
        $data = $request->validate(['stage' => ['required', Rule::in(['packing', 'loading', 'transit', 'delivery', 'damage'])], 'photo' => ['required', ...explode('|', JobPhotos::RULE)], 'note' => 'nullable|string|max:200',
            'key' => 'nullable|string|max:40', 'claim_key' => 'nullable|required_if:stage,damage|string|max:40'], ['photo.*' => 'This photo could not be read. Try another one.']);
        $claim = $data['stage'] === 'damage' ? Claim::where(['move_id' => $link->move_id, 'client_key' => $data['claim_key']])->firstOrFail()->id : null;
        abort_if($data['stage'] === 'delivery' && $this->signed($link) && ! JobPhoto::where(['move_id' => $link->move_id, 'client_key' => $data['key'] ?? ''])->exists(), 409, 'The delivery is already signed, so no photo can be added to it.');
        JobPhotos::add($link->move, $request->file('photo'), ['claim_id' => $claim, 'stage' => $data['stage'], 'source' => 'crew', 'note' => $data['note'] ?? null], $data['key'] ?? null);

        return $this->done($request, $token);
    }

    public function problem(Request $request, string $token): JsonResponse|RedirectResponse
    {
        $link = $this->work($request, $token);
        $data = $request->validate(['name' => 'required|string|max:160', 'problem' => ['required', Rule::in(array_keys(Claim::PROBLEMS))], 'note' => 'nullable|string|max:300', 'key' => 'required|string|max:40',
            'photos' => 'array|max:6', 'photos.*' => JobPhotos::RULE], ['name.required' => 'Write which item it is.']);
        $claim = JobClaims::report($link->move, ['items' => [$data]], 'crew', $this->by($link), $data['key']);
        foreach ($data['photos'] ?? [] as $n => $photo) {
            JobPhotos::add($link->move, $photo, ['claim_id' => $claim->id, 'stage' => 'damage', 'source' => 'crew'], substr($data['key'], 0, 37)."-{$n}");
        }

        return $this->done($request, $token);
    }

    public function proof(Request $request, string $token): JsonResponse|RedirectResponse
    {
        $link = $this->work($request, $token);
        $data = $request->validate([...ProofController::RULES, 'signature' => 'required|file|max:2048|mimetypes:image/png,image/jpeg', 'key' => 'required|string|max:40', 'signed_at' => 'nullable|date'],
            ProofController::MESSAGES);
        abort_unless(in_array($link->move->status, ['loaded', 'in_transit', 'delivered'], true), 409, 'Mark the goods as loaded first.');
        // The phone may send this hours after the signature. Its clock counts only when it is believable.
        $at = isset($data['signed_at']) ? Carbon::parse($data['signed_at'])->setTimezone(config('app.timezone')) : now();
        $data['signed_at'] = $at->between(now()->subDays(5), now()->addMinute()) ? $at : now();
        ProofController::keep($link->move, $data, $request->file('signature'), $this->by($link));

        return $this->done($request, $token);
    }
}
