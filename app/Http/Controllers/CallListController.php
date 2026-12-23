<?php

namespace App\Http\Controllers;

use App\Models\CallList;
use App\Services\CallLists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Call lists made by managers. */
class CallListController extends Controller
{
    private function people(): array
    {
        return ['people' => 'required|array|min:1|max:100', 'people.*' => ['integer', 'distinct', $this->own('users')->where('active', true)]];
    }

    private function filters(Request $request): array
    {
        $data = $request->validate([
            'filters' => 'nullable|array', 'filters.stages' => 'nullable|array|max:50', 'filters.stages.*' => $this->own('stages'), 'filters.sources' => 'nullable|array|max:100', 'filters.sources.*' => $this->own('sources'),
            'filters.owner' => ['nullable', 'regex:/^(none|\d{1,18})$/'], 'filters.city' => 'nullable|string|max:80', 'filters.tag' => 'nullable|string|max:30', 'filters.from' => 'nullable|date', 'filters.to' => 'nullable|date',
            'filters.move_from' => 'nullable|date', 'filters.move_to' => 'nullable|date', 'filters.quiet_days' => 'nullable|integer|between:0,365',
        ]);

        return array_filter($data['filters'] ?? [], fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    public function index(Request $request): Response
    {
        $f = $request->validate(['show' => 'nullable|in:open,closed']);
        $lists = CallList::where('status', $f['show'] ?? 'open')->with('creator:id,name')->withCount(['items', 'items as left_count' => fn ($q) => $q->where('status', 'pending'),
            'items as interested_count' => fn ($q) => $q->where('result', 'interested')])->orderBy('due_on', ($f['show'] ?? 'open') === 'open' ? 'asc' : 'desc')->latest('id')->paginate(25);

        return Inertia::render('Calls/Lists', ['filters' => (object) $f, 'lists' => $this->page($lists, fn ($l) => $l->toArray())]);
    }

    public function preview(Request $request): JsonResponse
    {
        return response()->json(['total' => CallLists::leads($this->filters($request))->count(), 'max' => CallLists::MAX]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => 'required|string|max:100', 'note' => 'nullable|string|max:2000', 'due_on' => 'required|date|after_or_equal:today|'.self::DAY, 'keep_owner' => 'boolean', ...$this->people()]);
        $filters = $this->filters($request);
        if (CallLists::leads($filters)->doesntExist()) {
            return back()->withErrors(['filters' => 'No lead matches. Change the filters.']);
        }
        $list = CallLists::create(['name' => $data['name'], 'note' => $data['note'] ?? null, 'due_on' => $data['due_on']], $filters, array_map(intval(...), $data['people']), $data['keep_owner'] ?? true);

        return redirect("/calls/lists/{$list->id}")->with('success', "List made with {$list->items()->count()} leads.");
    }

    public function show(Request $request, CallList $list): Response
    {
        $f = $request->validate(['person' => 'nullable|integer', 'state' => 'nullable|in:pending,done,removed']);
        $items = $list->items()->with(['lead:id,name,phone,pickup_city,drop_city,stage_id,do_not_call', 'user:id,name'])->when($f['person'] ?? null, fn ($q, $v) => $q->where('user_id', $v))
            ->when($f['state'] ?? null, fn ($q, $v) => $q->where('status', $v))->orderBy('position')->paginate(50);

        return Inertia::render('Calls/List', [
            'list' => $list->load('creator:id,name'), 'filters' => (object) $f, 'items' => $this->page($items, fn ($i) => $i->toArray()),
            'people' => $list->items()->toBase()->selectRaw("user_id, count(*) as total, sum(status = 'pending') as remaining, sum(attempts) as attempts, sum(result = 'interested') as interested, sum(result = 'call_back') as call_back")->groupBy('user_id')->get()
                ->map(fn ($r) => ['user_id' => $r->user_id, 'total' => (int) $r->total, 'left' => (int) $r->remaining, 'attempts' => (int) $r->attempts, 'interested' => (int) $r->interested, 'call_back' => (int) $r->call_back]),
            'results' => $list->items()->whereNotNull('result')->toBase()->selectRaw('result, count(*) as total')->groupBy('result')->pluck('total', 'result'),
        ]);
    }

    public function share(Request $request, CallList $list): RedirectResponse
    {
        abort_if($list->status === 'closed', 409, 'This list is closed.');
        $n = CallLists::share($list, array_map(intval(...), $request->validate($this->people())['people']));

        return back()->with('success', "{$n} calls shared.");
    }

    public function update(Request $request, CallList $list): RedirectResponse
    {
        $list->update($request->validate(['name' => 'sometimes|required|string|max:100', 'note' => 'sometimes|nullable|string|max:2000', 'due_on' => 'sometimes|required|date', 'status' => 'sometimes|required|in:open,closed']));

        return back()->with('success', $list->status === 'closed' ? 'List closed. Nobody gets calls from it any more.' : 'List saved.');
    }

    public function destroy(CallList $list): RedirectResponse
    {
        $list->delete();

        return redirect('/calls/lists')->with('success', 'List deleted. The calls that were made stay with the leads.');
    }
}
