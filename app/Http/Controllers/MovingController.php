<?php

namespace App\Http\Controllers;

use App\Models\Feedback;
use App\Models\Move;
use App\Models\MoveLink;
use App\Services\Moving;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Private links of a job, customer feedback and the settings for moves. */
class MovingController extends Controller
{
    private function trackData(Request $request): array
    {
        $data = $request->validate(['expires_on' => 'required|date|after_or_equal:today|before:+2 years', 'shares' => 'present|array', 'shares.*' => Rule::in(array_keys(MoveLink::SHARES))]);

        return ['expires_at' => now()->parse($data['expires_on'])->endOfDay()->startOfSecond(), 'shares' => array_values(array_unique($data['shares']))];
    }

    /** A new customer link replaces the old ones. */
    public function trackLink(Request $request, Move $move): RedirectResponse
    {
        $lead = $this->allow($move->lead);
        $data = $this->trackData($request);
        $url = DB::transaction(function () use ($move, $data, $lead) {
            MoveLink::where(['move_id' => $move->id, 'kind' => 'track', 'active' => true])->lockForUpdate()->get()->each->update(['active' => false]);
            $lead->log('job', "Tracking link made for {$move->number}");

            return MoveLink::make($move, 'track', $data)[1];
        });

        return back()->with('link', $url);
    }

    public function updateTrack(Request $request, Move $move): RedirectResponse
    {
        $this->allow($move->lead);
        $on = $request->validate(['active' => 'required|boolean'])['active'];
        $links = MoveLink::where(['move_id' => $move->id, 'kind' => 'track', 'active' => true])->get();
        $data = $on ? $this->trackData($request) : ['active' => false];
        $links->each->update($data);

        return back()->with('success', $on ? 'Saved.' : 'The customer link is switched off.');
    }

    public function crewLink(Request $request, Move $move): RedirectResponse
    {
        $lead = $this->allow($move->lead);
        abort_if(in_array($move->status, ['closed', 'cancelled'], true), 409, 'This job is over.');
        $person = $request->validate(['person' => 'required|string|max:80'], ['person.*' => 'Write who gets this link.'])['person'];
        [$link, $url, $pin] = MoveLink::make($move, 'crew', ['person' => $person, 'expires_at' => now()->addDays(120)]);
        $lead->log('job', "Crew link for {$move->number} made for {$person}");
        [$from, $to] = $link->window();

        return back()->with(['link' => $url, 'success' => "PIN: {$pin}. Send the link to {$person} and tell the PIN separately. It works from {$from->format('d M')} to {$to->format('d M Y')}. Both are shown only once."]);
    }

    public function switchOff(MoveLink $link): RedirectResponse
    {
        abort_unless($link->kind === 'crew', 404);
        $lead = $this->allow($link->move->lead);
        $link->update(['active' => false]);
        $lead->log('job', "Crew link of {$link->person} switched off");

        return back()->with('success', 'The crew link is switched off.');
    }

    public function feedback(Request $request): Response
    {
        $f = $request->validate(['rating' => 'nullable|in:happy,unhappy']);
        $all = fn () => $this->visible(Feedback::query());
        $page = $all()->with(['lead:id,name,phone', 'move:id,number,delivered_at'])
            ->when($f['rating'] ?? null, fn ($q, $v) => $v === 'happy' ? $q->where('rating', '>=', 4) : $q->where('rating', '<=', 3))->latest('id')->paginate(25);
        $sum = $all()->toBase()->selectRaw('count(*) as n, avg(rating) as average, sum(rating <= 3) as unhappy')->first();

        return Inertia::render('Feedback', ['filters' => (object) $f, 'summary' => ['count' => (int) $sum->n, 'average' => $sum->n ? round((float) $sum->average, 1) : null, 'unhappy' => (int) $sum->unhappy],
            'rows' => $this->page($page, fn ($r) => $r->toArray())]);
    }

    public function settings(): Response
    {
        return Inertia::render('MovingSettings', ['settings' => Moving::settings()]);
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'fov_percent' => 'required|numeric|between:0,20', 'insurance_percent' => 'required|numeric|between:0,20', 'risk_terms' => 'nullable|string|max:5000', 'claim_days' => 'required|integer|between:0,90',
            // Only Google's own addresses, so a typing mistake never sends customers to a strange page.
            'review_url' => ['nullable', 'url:https', 'max:500', 'regex:~^https://([\w-]+\.)*(google\.(com|co\.in)|g\.page|goo\.gl|share\.google)/~i'],
            'manager_id' => ['nullable', $this->own('users')->where('active', true)->whereIn('role', ['admin', 'manager'])],
        ], ['review_url.*' => 'Paste the review link from your Google Business Profile. It starts with https://g.page or https://search.google.com.']);
        $company = app(Tenant::class)->company();
        $company->update(['settings' => [...($company->settings ?? []), 'moving' => [...$data, 'risk_terms' => $data['risk_terms'] ?? '', 'review_url' => $data['review_url'] ?? '']]]);

        return back()->with('success', 'Settings saved.');
    }
}
