<?php

namespace App\Http\Controllers;

use App\Connections\GoogleSheets;
use App\Jobs\HandleHookEvent;
use App\Models\CapturedLead;
use App\Models\Connection;
use App\Models\HookEvent;
use App\Services\LeadCapture;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/** What arrived by itself, and what became of it. */
class CapturedController extends Controller
{
    private const OPEN = ['invalid', 'failed', 'waiting'];

    public function index(Request $request): Response
    {
        $f = $request->validate(['q' => 'nullable|string|max:100', 'via' => ['nullable', Rule::in(array_keys(CapturedLead::VIA))], 'show' => ['nullable', Rule::in(['open', ...array_keys(CapturedLead::RESULTS)])]]);
        $page = CapturedLead::with('lead:id,number,name')
            ->when($f['via'] ?? null, fn ($q, $v) => $q->where('via', $v))
            ->when($f['show'] ?? null, fn ($q, $v) => $q->whereIn('result', $v === 'open' ? self::OPEN : [$v]))
            ->when(trim($f['q'] ?? ''), fn ($q, $v) => $q->where(fn ($q) => $q->where('name', 'like', $this->like($v))->orWhere('phone', 'like', $this->like($v))->orWhere('campaign', 'like', $this->like($v))))
            ->latest()->latest('id')->paginate(25);

        return Inertia::render('Captured/Index', ['filters' => (object) $f, 'via' => CapturedLead::VIA, 'results' => CapturedLead::RESULTS, 'open' => CapturedLead::whereIn('result', self::OPEN)->count(),
            'connected' => Connection::where('active', true)->whereIn('provider', array_keys(CapturedLead::VIA))->pluck('provider'),
            'entries' => $this->page($page, fn ($c) => [...$c->only('id', 'via', 'result', 'error', 'name', 'phone', 'campaign', 'campaign_id', 'ad', 'ad_id', 'form', 'form_id', 'landing_page', 'created_at', 'lead'), 'details' => (object) LeadCapture::details($c)])]);
    }

    public function retry(Request $request, CapturedLead $captured): RedirectResponse
    {
        abort_unless(in_array($captured->result, [...self::OPEN, 'spam'], true), 409, 'This enquiry is already handled.');
        $typed = $request->validate(['name' => 'nullable|string|max:120', 'phone' => 'nullable|string|max:30']);
        if (! empty($typed['phone']) && ! LeadCapture::phone($typed['phone'])) {
            return back()->withErrors(['phone' => 'Enter a phone number with at least 10 digits.']);
        }
        try {
            // Details that could not be fetched are asked for again. Everything else is already here.
            $event = $captured->result !== 'spam' && empty($typed['phone']) && $captured->hook_event_id ? HookEvent::whereIn('status', ['failed', 'new'])->find($captured->hook_event_id) : null;
            if ($event) {
                HandleHookEvent::dispatch($event->id);

                return back()->with('success', 'Packo is trying this one again. Open the page again in a moment to see the result.');
            }
            $row = LeadCapture::again($captured, $typed);
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', $captured->fresh()->error ?? 'It did not work. Try again later.');
        }

        return $row->lead_id ? back()->with('success', $row->result === 'added' ? 'The lead is added.' : 'The enquiry is on the timeline of the lead with this phone number.') : back()->with('error', $row->error ?? 'It did not work.');
    }

    /** The script holds the secret address, so only admins see it. */
    public function sheet(): Response
    {
        $c = Connection::for('google-sheets');

        return Inertia::render('Captured/Sheet', ['script' => $c ? GoogleSheets::script($c->hookUrl()) : null, 'last' => $c?->last_event_at]);
    }
}
