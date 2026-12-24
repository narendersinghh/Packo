<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Lead;
use App\Models\Move;
use App\Models\Survey;
use App\Models\Task;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TaskController extends Controller
{
    private function rules(): array
    {
        return [
            'title' => 'required|string|max:160', 'type' => 'required|string|max:40', 'priority' => ['required', Rule::in(['low', 'medium', 'high', 'urgent'])],
            'due_at' => 'required|date|'.self::MOMENT, 'notes' => 'nullable|string|max:3000', 'lead_id' => ['nullable', $this->own('leads')],
            'assignee_id' => ['nullable', $this->own('users')->where('active', true)],
        ];
    }

    private function mine(Task|Event $record, string $field): void
    {
        abort_unless(auth()->user()->seesAll() || $record->{$field} === auth()->id(), 403);
    }

    public function index(Request $request): Response
    {
        $f = $request->validate(['who' => ['nullable', Rule::in(['me', 'team'])], 'show' => ['nullable', Rule::in(['late', 'today', 'pending', 'done', 'cancelled'])],
            'type' => 'nullable|string|max:40', 'priority' => 'nullable|string|max:10']);
        $team = ($f['who'] ?? 'me') === 'team' && $request->user()->seesAll();
        $base = fn () => Task::query()->when(! $team, fn ($q) => $q->where('assignee_id', auth()->id()))
            ->when($f['type'] ?? null, fn ($q, $v) => $q->where('type', $v))->when($f['priority'] ?? null, fn ($q, $v) => $q->where('priority', $v));
        $scopes = [
            'late' => fn ($q) => $q->where('status', 'pending')->where('due_at', '<', now()),
            'today' => fn ($q) => $q->where('status', 'pending')->whereBetween('due_at', [today(), now()->endOfDay()]),
            'pending' => fn ($q) => $q->where('status', 'pending'), 'done' => fn ($q) => $q->where('status', 'done'), 'cancelled' => fn ($q) => $q->where('status', 'cancelled'),
        ];
        $show = $f['show'] ?? 'pending';
        $tasks = $scopes[$show]($base())->with(['lead:id,name,phone,do_not_call', 'assignee:id,name'])
            ->orderBy('due_at', in_array($show, ['done', 'cancelled'], true) ? 'desc' : 'asc')->paginate(30);

        return Inertia::render('Tasks', [
            'filters' => (object) [...$f, 'who' => $team ? 'team' : 'me', 'show' => $show],
            'tasks' => $this->page($tasks, fn ($t) => $t->toArray()),
            'counts' => ['late' => $scopes['late']($base())->count(), 'today' => $scopes['today']($base())->count(), 'pending' => $scopes['pending']($base())->count()],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules(), [], ['title' => 'task']);
        if (! empty($data['lead_id'])) {
            $this->allow(Lead::find($data['lead_id']));
        }
        $data['assignee_id'] = $request->user()->seesAll() ? ($data['assignee_id'] ?? auth()->id()) : auth()->id();
        $task = Task::create([...$data, 'created_by' => auth()->id()]);
        $task->lead?->log('task', 'Task added: '.$task->title);

        return back()->with('success', 'Task added.');
    }

    public function update(Request $request, Task $task): RedirectResponse
    {
        $this->mine($task, 'assignee_id');
        $rules = array_map(fn ($r) => ['sometimes', ...(is_array($r) ? $r : explode('|', $r))], $this->rules());
        // Someone who left may stay on an old task, but nobody new can be given to a switched-off person.
        $rules['assignee_id'] = ['sometimes', 'required', $request->integer('assignee_id') === $task->assignee_id ? $this->own('users') : $this->own('users')->where('active', true)];
        $data = $request->validate([...$rules, 'status' => ['sometimes', Rule::in(['pending', 'done', 'cancelled'])]], [], ['title' => 'task']);
        // A task on someone else's lead can be given to this person, so only a different lead is checked.
        if (! empty($data['lead_id']) && (int) $data['lead_id'] !== $task->lead_id) {
            $this->allow(Lead::find($data['lead_id']));
        }
        if (! $request->user()->seesAll()) {
            unset($data['assignee_id']);
        }
        if (isset($data['status']) && $data['status'] !== $task->status) {
            $data['completed_at'] = $data['status'] === 'done' ? now() : null;
            $task->lead?->log('task', 'Task '.($data['status'] === 'pending' ? 'reopened' : $data['status']).': '.$task->title);
        }
        $task->update($data);

        return back();
    }

    /** Move every late task of this user to a new time. */
    public function reschedule(Request $request): RedirectResponse
    {
        $due = $request->validate(['due_at' => 'required|date|after:now|'.self::MOMENT])['due_at'];
        $count = Task::where(['assignee_id' => auth()->id(), 'status' => 'pending'])->where('due_at', '<', now())->update(['due_at' => Carbon::parse($due)]);
        if ($count) {
            AuditLog::record('moved late tasks', null, null, "{$count} tasks");
        }

        return back()->with('success', "{$count} late tasks moved.");
    }

    public function destroy(Task $task): RedirectResponse
    {
        $this->mine($task, 'assignee_id');
        $task->delete();

        return back();
    }

    public function calendar(Request $request): Response
    {
        $f = $request->validate(['month' => 'nullable|date_format:Y-m', 'who' => ['nullable', Rule::in(['me', 'team'])]]);
        $month = Carbon::createFromFormat('!Y-m', $f['month'] ?? date('Y-m'));
        $from = $month->copy()->startOfWeek(Carbon::MONDAY);
        $to = $month->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY);
        $team = ($f['who'] ?? 'team') === 'team' && $request->user()->seesAll();
        $me = auth()->id();
        $range = [$from, $to];
        $item = fn (string $kind, $at, string $title, string $url, ?string $detail = null, array $more = []) => ['kind' => $kind, 'at' => $at->toIso8601String(), 'title' => $title, 'url' => $url, 'detail' => $detail] + $more;

        $items = collect()
            ->concat(Task::where('status', 'pending')->whereBetween('due_at', $range)->when(! $team, fn ($q) => $q->where('assignee_id', $me))->with('lead:id,name')->limit(500)->get()
                ->map(fn ($t) => $item($t->due_at->isPast() ? 'late' : 'task', $t->due_at, $t->title, $t->lead_id ? "/leads/{$t->lead_id}?tab=tasks" : '/tasks', $t->lead?->name)))
            ->concat(Event::whereBetween('starts_at', $range)->when(! $team, fn ($q) => $q->where('user_id', $me))->with('lead:id,name')->limit(300)->get()
                ->map(fn ($e) => $item('event', $e->starts_at, $e->title, $e->lead_id ? "/leads/{$e->lead_id}" : '', $e->lead?->name, ['event' => $e->only('id', 'title', 'notes', 'lead_id', 'starts_at', 'ends_at')])))
            ->concat($this->visible(Survey::query())->has('lead')->where('status', 'scheduled')->whereBetween('scheduled_at', $range)->when(! $team, fn ($q) => $q->where(fn ($q) => $q->where('surveyor_id', $me)->orWhereHas('lead', fn ($q) => $q->where('owner_id', $me))))
                ->with('lead:id,name')->limit(300)->get()->map(fn ($s) => $item('survey', $s->scheduled_at, 'Survey: '.$s->lead?->name, "/surveys/{$s->id}")))
            ->concat($this->visible(Move::query())->where('status', '!=', 'cancelled')->whereBetween('loading_date', $range)->when(! $team, fn ($q) => $q->whereHas('lead', fn ($q) => $q->where('owner_id', $me)))
                ->with('lead:id,name')->limit(300)->get()->map(fn ($m) => $item('job', $m->loading_date, "Loading: {$m->lead?->name}", "/jobs/{$m->id}", $m->number, ['allDay' => true])))
            ->concat(Lead::visibleTo($request->user())->when(! $team, fn ($q) => $q->where('owner_id', $me))->whereNull('closed_at')->whereBetween('next_follow_up_at', $range)->limit(500)->get(['id', 'name', 'next_follow_up_at'])
                ->map(fn ($l) => $item('follow_up', $l->next_follow_up_at, 'Follow up: '.$l->name, "/leads/{$l->id}")))
            ->sortBy('at')->values();

        return Inertia::render('Calendar', ['month' => $month->format('Y-m'), 'from' => $from->toDateString(), 'days' => (int) round($from->diffInDays($to)), 'who' => $team ? 'team' : 'me', 'items' => $items]);
    }

    private function eventData(Request $request, ?Event $event = null): array
    {
        $data = $request->validate(['title' => 'required|string|max:160', 'starts_at' => 'required|date|'.self::MOMENT, 'ends_at' => 'required|date|after_or_equal:starts_at|'.self::MOMENT,
            'notes' => 'nullable|string|max:3000', 'lead_id' => ['nullable', $this->own('leads')]]);
        if (! empty($data['lead_id']) && (int) $data['lead_id'] !== $event?->lead_id) {
            $this->allow(Lead::find($data['lead_id']));
        }

        return $data;
    }

    public function storeEvent(Request $request): RedirectResponse
    {
        Event::create([...$this->eventData($request), 'user_id' => auth()->id()]);

        return back()->with('success', 'Event added.');
    }

    public function updateEvent(Request $request, Event $event): RedirectResponse
    {
        $this->mine($event, 'user_id');
        $event->update($this->eventData($request, $event));

        return back()->with('success', 'Event saved.');
    }

    public function destroyEvent(Event $event): RedirectResponse
    {
        $this->mine($event, 'user_id');
        $event->delete();

        return back();
    }
}
