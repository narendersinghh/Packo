<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Call;
use App\Models\CallHold;
use App\Models\CallListItem;
use App\Models\Lead;
use App\Models\User;
use App\Services\CallQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** The "Next call" screen. */
class CallController extends Controller
{
    private function filters(Request $request): array
    {
        return $request->validate(['only' => ['nullable', Rule::in(CallQueue::KINDS)], 'list' => 'nullable|integer']);
    }

    public function index(Request $request): Response
    {
        $f = $this->filters($request);
        $user = $request->user();
        $hold = CallQueue::current($user);

        return Inertia::render('Calls/Next', [
            'filters' => (object) $f, 'counts' => CallQueue::counts($user), 'current' => $hold ? $this->card($hold, $user) : null,
            'lists' => CallListItem::join('call_lists as cl', 'cl.id', '=', 'call_list_items.call_list_id')->where(['call_list_items.user_id' => $user->id, 'cl.status' => 'open'])->toBase()
                ->selectRaw("cl.id, cl.name, cl.due_on, count(*) as total, sum(call_list_items.status = 'pending') as remaining")->groupBy('cl.id', 'cl.name', 'cl.due_on')->having('remaining', '>', 0)->orderBy('cl.due_on')->get()
                ->map(fn ($l) => ['id' => $l->id, 'name' => $l->name, 'due_on' => $l->due_on, 'total' => (int) $l->total, 'left' => (int) $l->remaining]),
            'today' => Call::where('user_id', $user->id)->where('started_at', '>=', today())->toBase()
                ->selectRaw("coalesce(sum(direction = 'outgoing'), 0) as made, coalesce(sum(outcome = 'connected'), 0) as spoke, coalesce(sum(result = 'interested'), 0) as interested")->first(),
        ]);
    }

    /** What the caller needs to know, and no more. */
    private function card(CallHold $hold, User $user): array
    {
        $lead = Lead::with('owner:id,name')->findOrFail($hold->lead_id);
        $item = $hold->item_id ? CallListItem::with('list:id,name,note,due_on')->find($hold->item_id) : null;
        $quote = $lead->quotations()->whereIn('status', ['sent', 'accepted', 'rejected'])->latest('id')->first();
        $note = $lead->activities()->where('type', 'note')->with('user:id,name')->latest('id')->first();
        $task = $lead->tasks()->where(['status' => 'pending', 'assignee_id' => $user->id])->where('due_at', '<=', now())->orderBy('due_at')->first();

        return [
            'kind' => $hold->kind,
            'lead' => $lead->only('id', 'number', 'name', 'phone', 'alt_phone', 'do_not_call', 'stage_id', 'source_id', 'rating', 'value_paise', 'move_type', 'home_size', 'move_date', 'move_date_to', 'pickup_city', 'drop_city', 'requirements', 'next_follow_up_at', 'created_at', 'tags')
                + ['owner' => $lead->owner?->name],
            'open' => $user->seesAll() || $lead->owner_id === $user->id,
            'list' => $item?->list?->only('id', 'name', 'note', 'due_on'), 'attempts' => $item?->attempts ?? 0,
            'task' => $task?->only('title', 'due_at', 'notes'),
            'calls' => $lead->calls()->with('user:id,name')->latest('started_at')->latest('id')->limit(4)->get(['id', 'user_id', 'direction', 'outcome', 'result', 'duration_sec', 'notes', 'started_at']),
            'note' => $note ? ['body' => $note->body, 'by' => $note->user?->name, 'at' => $note->created_at] : null,
            'quotation' => $quote ? [...$quote->only('status', 'total_paise', 'sent_at', 'viewed_at', 'valid_until'), 'label' => $quote->label()] : null,
        ];
    }

    public function next(Request $request): RedirectResponse
    {
        $this->advance($request);

        return back();
    }

    private function advance(Request $request): void
    {
        $f = $this->filters($request);
        $before = CallQueue::current($request->user())?->id;
        $hold = CallQueue::next($request->user(), $f['only'] ?? (isset($f['list']) ? 'list' : null), $f['list'] ?? null);
        if ($hold && $hold->id !== $before) {
            AuditLog::record('opened', Lead::find($hold->lead_id));
        }
        if (! $hold) {
            $request->session()->flash('success', 'No more calls here for now.');
        }
    }

    /** Asked just before the phone starts to ring, because a lead can be marked "do not call" at any moment. */
    public function dial(Request $request, Lead $lead): JsonResponse
    {
        abort_unless(CallQueue::allows($request->user(), $lead), 403);
        if (! CallQueue::dial($request->user(), $lead)) {
            return response()->json(['message' => $lead->do_not_call ? 'This customer asked not to be called.' : 'This lead is no longer held for you.'], 409);
        }

        return response()->json(['ok' => true]);
    }

    /** Someone who does not hold this lead for a call may touch it only when it is theirs anyway. */
    private function holds(Request $request, Lead $lead): void
    {
        if (! CallHold::where(['lead_id' => $lead->id, 'user_id' => $request->user()->id])->exists()) {
            $this->allow($lead);
        }
    }

    public function result(Request $request, Lead $lead): RedirectResponse
    {
        $this->holds($request, $lead);
        $data = $request->validate([
            'result' => ['required', Rule::in(CallQueue::RESULTS)], 'at' => ['nullable', 'required_if:result,call_back', 'date', 'after:now'], 'notes' => 'nullable|string|max:2000',
            'duration_sec' => 'nullable|integer|between:0,36000', 'lost_reason_id' => ['nullable', $this->own('lost_reasons')], 'stop' => 'boolean',
        ], ['at.required_if' => 'Choose when to call back.', 'at.after' => 'Choose a time that is still to come.']);
        // Only the person holding the lead can save, so pressing the button twice saves one call.
        abort_unless(CallQueue::finish($request->user(), $lead, $data), 409, 'This call was already saved, or the lead went to somebody else.');
        if ($data['stop'] ?? false) {
            return back()->with('success', 'Call saved.');
        }
        $this->advance($request);

        return back();
    }

    public function skip(Request $request, Lead $lead): RedirectResponse
    {
        $this->holds($request, $lead);
        CallQueue::skip($request->user(), $lead);
        $this->advance($request);

        return back();
    }

    public function stop(Request $request): RedirectResponse
    {
        CallQueue::release($request->user());

        return back();
    }
}
