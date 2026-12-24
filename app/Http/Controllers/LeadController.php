<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Call;
use App\Models\CustomField;
use App\Models\Lead;
use App\Models\SavedView;
use App\Models\Source;
use App\Models\Stage;
use App\Services\Automations;
use App\Services\Billing;
use App\Services\CallLog;
use App\Services\CallQueue;
use App\Services\Leads;
use App\Support\Slots;
use App\Support\India;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeadController extends Controller
{
    /** 10 to 15 digits, however they are spaced. */
    private const PHONE = 'regex:/^(?=(?:\D*\d){10,15}\D*$)[0-9+\-\s()]{10,20}$/';

    private const LIST = ['id', 'number', 'name', 'phone', 'stage_id', 'source_id', 'owner_id', 'rating', 'value_paise', 'tags', 'pickup_city', 'drop_city',
        'home_size', 'move_date', 'next_follow_up_at', 'do_not_call', 'created_at'];

    private const SORTS = ['newest' => ['created_at', 'desc'], 'oldest' => ['created_at', 'asc'], 'follow_up' => ['next_follow_up_at', 'asc'],
        'move_date' => ['move_date', 'asc'], 'value' => ['value_paise', 'desc'], 'name' => ['name', 'asc']];

    private function filters(Request $request): array
    {
        return $request->validate([
            'q' => 'nullable|string|max:100', 'stage' => 'nullable|integer', 'source' => 'nullable|integer', 'owner' => 'nullable|string|max:20',
            'follow' => ['nullable', Rule::in(['overdue', 'today', 'due', 'week'])], 'from' => 'nullable|date', 'to' => 'nullable|date',
            'sort' => ['nullable', Rule::in(array_keys(self::SORTS))], 'view' => ['nullable', Rule::in(['list', 'board'])], 'branch' => 'nullable|integer',
        ]);
    }

    private function query(array $f, bool $withStage = true): Builder
    {
        $q = Lead::visibleTo(auth()->user());
        if ($term = trim($f['q'] ?? '')) {
            $q->where(function ($q) use ($term) {
                $digits = preg_replace('/\D/', '', $term);
                $q->where('name', 'like', $this->like($term))->orWhere('company_name', 'like', $this->like($term));
                if (strlen($digits) >= 3) {
                    $q->orWhere('phone_key', 'like', '%'.substr($digits, -10).'%')->orWhere('number', (int) substr($digits, 0, 9));
                }
            });
        }
        $q->when($withStage && ! empty($f['stage']), fn ($q) => $q->where('stage_id', $f['stage']))
            ->when($f['branch'] ?? null, fn ($q, $v) => $q->where('branch_id', $v))
            ->when($f['source'] ?? null, fn ($q, $v) => $q->where('source_id', $v))
            ->when($f['owner'] ?? null, fn ($q, $v) => match ($v) {
                'me' => $q->where('owner_id', auth()->id()), 'none' => $q->whereNull('owner_id'), default => $q->where('owner_id', (int) $v),
            })
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<', date('Y-m-d', strtotime($v.' +1 day'))));
        // Won and lost leads need no follow-up, as on the dashboard.
        $q->when($f['follow'] ?? null, fn ($q) => $q->whereNull('closed_at'));
        match ($f['follow'] ?? null) {
            'overdue' => $q->where('next_follow_up_at', '<', now()), 'today' => $q->whereBetween('next_follow_up_at', [today(), now()->endOfDay()]),
            'due' => $q->where('next_follow_up_at', '<=', now()->endOfDay()),
            'week' => $q->whereBetween('next_follow_up_at', [today(), now()->addDays(7)]), default => null,
        };

        return $q;
    }

    public function index(Request $request): Response
    {
        $f = $this->filters($request);
        [$column, $direction] = self::SORTS[$f['sort'] ?? 'newest'];
        $order = fn ($q) => $q->when($direction === 'asc', fn ($q) => $q->orderByRaw("{$column} is null"))->orderBy($column, $direction)->orderBy('id', 'desc');
        $counts = $this->query($f, false)->toBase()->select('stage_id', DB::raw('count(*) as leads'), DB::raw('sum(value_paise) as value'))->groupBy('stage_id')->get();

        $props = [
            'filters' => (object) $f,
            'counts' => $counts->mapWithKeys(fn ($r) => [$r->stage_id => ['leads' => (int) $r->leads, 'value' => (int) $r->value]]),
            'views' => SavedView::where('user_id', auth()->id())->orderBy('name')->get(['id', 'name', 'filters']),
        ];
        if (($f['view'] ?? 'list') === 'board') {
            $props['board'] = Stage::orderBy('position')->pluck('id')
                ->mapWithKeys(fn ($id) => [$id => $order($this->query($f, false)->where('stage_id', $id))->limit(40)->get(self::LIST)]);
        } else {
            $props['leads'] = $this->page($order($this->query($f))->paginate(25, self::LIST), fn ($l) => $l->toArray());
        }

        return Inertia::render('Leads/Index', $props);
    }

    private function rules(?Lead $lead = null): array
    {
        $rules = [
            'name' => 'required|string|max:120', 'phone' => ['required', 'string', 'max:20', self::PHONE],
            'alt_phone' => 'nullable|string|max:20', 'email' => 'nullable|email|max:255', 'company_name' => 'nullable|string|max:120',
            'source_id' => ['nullable', $this->own('sources')], 'rating' => 'integer|between:0,5', 'value_paise' => 'integer|min:0|max:99999999999',
            'tags' => 'array|max:15', 'tags.*' => 'string|max:30', 'do_not_call' => 'boolean',
            'move_type' => Rule::in(['home', 'office', 'vehicle', 'storage', 'other']), 'home_size' => 'nullable|string|max:30',
            'move_date' => 'nullable|date|'.self::DAY, 'move_date_to' => 'nullable|date|after_or_equal:move_date|'.self::DAY, 'requirements' => 'nullable|string|max:5000',
            'next_follow_up_at' => 'nullable|date|'.self::MOMENT, 'custom' => 'array',
        ];
        foreach (['pickup', 'drop'] as $end) {
            $rules += [$end.'_address' => 'nullable|string|max:300', $end.'_city' => 'nullable|string|max:80', $end.'_state' => ['nullable', Rule::in(array_keys(India::STATES))],
                $end.'_pincode' => 'nullable|digits:6', $end.'_floor' => 'nullable|integer|between:-5,120', $end.'_lift' => 'nullable|boolean', $end.'_truck_access' => 'nullable|boolean'];
        }
        if (! $lead) {
            $rules += ['stage_id' => ['nullable', $this->own('stages')], 'lost_reason_id' => ['nullable', $this->own('lost_reasons')], 'owner_id' => ['nullable', $this->own('users')->where('active', true)]];
        }
        foreach (CustomField::where('active', true)->get() as $field) {
            $rules['custom.'.$field->id] = [$field->required ? 'required' : 'nullable', ...match ($field->type) {
                'number' => ['numeric'], 'date' => ['date'], 'yesno' => ['boolean'], 'dropdown' => [Rule::in($field->options ?? [])], default => ['string', 'max:2000'],
            }];
        }

        return $rules;
    }

    private function messages(): array
    {
        $messages = ['phone.regex' => 'Enter a phone number with at least 10 digits.'];
        foreach (CustomField::where(['active' => true, 'required' => true])->get() as $field) {
            $messages["custom.{$field->id}.required"] = "{$field->label} is required.";
        }

        return $messages;
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules(), $this->messages());
        if (! $request->user()->seesAll()) {
            $data['owner_id'] = $request->user()->id;
        }
        $lead = Leads::create($data);

        return redirect("/leads/{$lead->id}")->with('success', "Lead {$lead->number} added.");
    }

    public function update(Request $request, Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        $data = $request->validate($this->rules($lead), $this->messages());
        if (isset($data['custom'])) {
            // Fields that are hidden now are not in the form, but their values must stay.
            $data['custom'] = array_replace($lead->custom ?? [], $data['custom']);
        }
        $lead->update([...$data, 'phone_key' => Lead::phoneKey($data['phone'])]);
        if ($changed = array_diff(array_keys($lead->getChanges()), ['updated_at', 'phone_key'])) {
            $lead->log('system', 'Updated '.str_replace('_', ' ', implode(', ', array_slice($changed, 0, 8))));
        }

        return back()->with('success', 'Lead saved.');
    }

    /** Small edits made straight from the lead page. */
    public function quick(Request $request, Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        $lead->update($request->validate(['rating' => 'sometimes|integer|between:0,5', 'do_not_call' => 'sometimes|boolean',
            'next_follow_up_at' => 'sometimes|nullable|date|'.self::MOMENT, 'tags' => 'sometimes|array|max:15', 'tags.*' => 'string|max:30']));

        return back();
    }

    public function show(Lead $lead): Response
    {
        $this->allow($lead);
        $money = fn ($m) => $m->only('id', 'number', 'status', 'total_paise', 'issue_date', 'version', 'type', 'balance_paise');

        return Inertia::render('Leads/Show', [
            'lead' => $lead->load('lostReason:id,name'),
            'extras' => (object) Slots::data('Lead', $lead),
            'score' => Leads::score($lead),
            'activities' => $lead->activities()->with('user:id,name')->latest()->latest('id')->limit(200)->get(),
            'tasks' => $lead->tasks()->with('assignee:id,name')->orderByRaw("status = 'pending' desc")->orderBy('due_at')->get(),
            'calls' => $lead->calls()->with('user:id,name')->latest('started_at')->limit(50)->get(),
            'surveys' => $lead->surveys()->with('surveyor:id,name')->withCount('items')->latest('id')->get(),
            'quotations' => $lead->quotations()->latest('id')->get()->map(fn ($q) => [...$q->only('id', 'status', 'total_paise', 'issue_date', 'valid_until', 'viewed_at'),
                'label' => $q->label(), 'expired' => $q->isExpired()]),
            'jobs' => $lead->moves()->latest('id')->get(['id', 'number', 'status', 'loading_date', 'delivery_date']),
            'invoices' => $lead->invoices()->latest('id')->get()->map(fn ($i) => $money($i) + ['pay_status' => $i->paymentStatus()]),
            'payments' => $lead->payments()->latest('id')->get(['id', 'number', 'kind', 'amount_paise', 'mode', 'received_on', 'voided_at']),
            'unallocated' => Billing::unallocated($lead->id),
            'files' => $lead->attachments()->latest('id')->get(),
        ]);
    }

    /** Deletes the lead, its customer links and open tasks. Leads with jobs or money are kept. */
    private function remove(Lead $lead): bool
    {
        if ($lead->moves()->exists() || $lead->invoices()->exists() || $lead->payments()->exists()) {
            return false;
        }
        $lead->quotations()->update(['token_hash' => null]);
        $lead->tasks()->where('status', 'pending')->update(['status' => 'cancelled']);

        return (bool) $lead->delete();
    }

    public function destroy(Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        if (! $this->remove($lead)) {
            return back()->with('error', 'This lead has jobs, invoices or payments, so it cannot be deleted. Mark it as lost instead.');
        }

        return redirect('/leads')->with('success', "Lead {$lead->number} deleted.");
    }

    public function stage(Request $request, Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        $data = $request->validate(['stage_id' => ['required', $this->own('stages')], 'lost_reason_id' => ['nullable', $this->own('lost_reasons')]]);
        Leads::moveTo($lead, Stage::findOrFail($data['stage_id']), $data['lost_reason_id'] ?? null);

        return back();
    }

    public function owner(Request $request, Lead $lead): RedirectResponse
    {
        $data = $request->validate(['owner_id' => ['nullable', $this->own('users')->where('active', true)]]);
        Leads::assign($lead, $data['owner_id'] ?? null);

        return back();
    }

    public function note(Request $request, Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        $lead->log('note', $request->validate(['body' => 'required|string|max:5000'])['body']);
        AuditLog::record('added a note', $lead);

        return back();
    }

    public function call(Request $request, Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        $data = $request->validate([
            'direction' => ['required', Rule::in(['outgoing', 'incoming'])], 'outcome' => ['required', Rule::in(Call::OUTCOMES)],
            'result' => ['nullable', Rule::in(Call::RESULTS)], 'duration_sec' => 'integer|between:0,36000', 'notes' => 'nullable|string|max:2000',
            'started_at' => 'nullable|date|before_or_equal:now|'.self::MOMENT, 'next_follow_up_at' => ['nullable', Rule::requiredIf($request->input('outcome') === 'connected' && $request->input('result') === 'call_back'), 'date', 'after:now', ...explode('|', self::MOMENT)],
        ], ['next_follow_up_at.required' => 'Choose when to call back.', 'next_follow_up_at.after' => 'Choose a time that is still to come.', 'duration_sec.between' => 'A call can last 10 hours at most.']);
        $connected = $data['outcome'] === 'connected';
        $result = $connected ? ($data['result'] ?? null) : null;
        $planned = null;
        DB::transaction(function () use ($lead, $data, $connected, $result, &$planned) {
            CallLog::typed($lead, [
                'user_id' => auth()->id(), 'phone' => $lead->phone, 'direction' => $data['direction'], 'outcome' => $data['outcome'],
                'result' => $result, 'duration_sec' => $connected ? ($data['duration_sec'] ?? 0) : 0,
                'notes' => $data['notes'] ?? null, 'started_at' => $data['started_at'] ?? now(),
            ]);
            $text = ucfirst($data['direction']).' call: '.str_replace('_', ' ', $data['outcome']);
            $text .= $result ? ', '.str_replace('_', ' ', $result) : '';
            $lead->log('call', $text.(! empty($data['notes']) ? "\n".$data['notes'] : ''));
            if (in_array($result, ['interested', 'call_back'], true)) {
                Leads::reopen($lead, auth()->user());
            }
            $changes = $result === 'do_not_call' ? ['do_not_call' => true] : [];
            // The same plan as on Next call, so that no lead is forgotten and a follow-up that was just done is not late any more.
            $due = ! $lead->closed_at && $lead->next_follow_up_at?->isPast();
            $planned = match (true) {
                ! empty($data['next_follow_up_at']) => null,
                $result === 'interested' && ! $lead->closed_at && ($due || ! $lead->next_follow_up_at) => now()->addDay()->setTime(11, 0),
                $due && in_array($data['outcome'], ['no_answer', 'busy', 'switched_off'], true) => CallQueue::later(),
                default => null,
            };
            if ($at = $data['next_follow_up_at'] ?? $planned) {
                $changes['next_follow_up_at'] = $at;
            } elseif (in_array($result, ['not_interested', 'do_not_call'], true)) {
                $changes['next_follow_up_at'] = null;
            }
            if ($changes) {
                $lead->update($changes);
            }
        });

        return back()->with('success', 'Call saved.'.($planned ? ' Next follow-up: '.$planned->format('j M, g:i a').'.' : ''));
    }

    /** Header search. */
    public function search(Request $request): JsonResponse
    {
        $term = $request->validate(['q' => 'required|string|min:2|max:100'])['q'];

        return response()->json($this->query(['q' => $term])->latest()->limit(8)->get(['id', 'number', 'name', 'phone', 'pickup_city', 'drop_city']));
    }

    /** Warns about an existing lead without revealing details the user may not see. */
    public function duplicate(Request $request): JsonResponse
    {
        $key = Lead::phoneKey((string) $request->query('phone'));
        if (strlen($key) < 10) {
            return response()->json(null);
        }
        $lead = Lead::where('phone_key', $key)->when($request->integer('except'), fn ($q, $id) => $q->whereKeyNot($id))->first();
        $visible = $lead && ($request->user()->seesAll() || $lead->owner_id === $request->user()->id);

        return response()->json($lead ? ['number' => $lead->number, 'id' => $visible ? $lead->id : null, 'name' => $visible ? $lead->name : null] : null);
    }

    public function bulk(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ids' => 'required|array|max:200', 'ids.*' => 'integer', 'action' => ['required', Rule::in(['stage', 'owner', 'tag', 'delete'])],
            'stage_id' => ['required_if:action,stage', 'nullable', $this->own('stages')], 'lost_reason_id' => ['nullable', $this->own('lost_reasons')],
            'owner_id' => ['nullable', $this->own('users')->where('active', true)], 'tag' => 'required_if:action,tag|nullable|string|max:30',
        ]);
        $leads = Lead::whereIn('id', $data['ids'])->with('stage')->get();
        $skipped = 0;
        DB::transaction(function () use ($leads, $data, &$skipped) {
            $stage = $data['action'] === 'stage' ? Stage::findOrFail($data['stage_id']) : null;
            foreach ($leads as $lead) {
                match ($data['action']) {
                    'stage' => Leads::moveTo($lead, $stage, $data['lost_reason_id'] ?? null),
                    'owner' => Leads::assign($lead, $data['owner_id'] ?? null),
                    'tag' => $lead->update(['tags' => array_values(array_unique([...($lead->tags ?? []), $data['tag']]))]),
                    'delete' => $this->remove($lead) || $skipped++,
                };
            }
        });

        return back()->with('success', (count($leads) - $skipped).' leads updated.'.($skipped ? " {$skipped} kept because they have jobs, invoices or payments." : ''));
    }

    public function import(Request $request): JsonResponse
    {
        $data = $request->validate(['rows' => 'required|array|min:1|max:500', 'rows.*' => 'array', 'source_id' => ['nullable', $this->own('sources')], 'assign' => 'boolean']);
        $sources = Source::pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [mb_strtolower($name) => $id]);
        $known = array_fill_keys(Lead::whereIn('phone_key', array_map(fn ($r) => Lead::phoneKey((string) ($r['phone'] ?? '')), $data['rows']))->pluck('phone_key')->all(), true);
        $result = ['added' => 0, 'duplicates' => 0, 'errors' => [], 'sources' => []];

        foreach ($data['rows'] as $i => $row) {
            // The export puts ' before cells that a spreadsheet would run as a formula.
            $row = array_map(fn ($v) => is_string($v) ? (preg_replace("/^'(?=[=+\\-@])/", '', trim($v)) ?: null) : $v, $row);
            $row['move_date'] = self::sheetDate($row['move_date'] ?? null);
            $check = Validator::make($row, [
                'name' => 'required|string|max:120', 'phone' => ['required', self::PHONE], 'email' => 'nullable|email|max:255',
                'pickup_city' => 'nullable|string|max:80', 'drop_city' => 'nullable|string|max:80', 'home_size' => 'nullable|string|max:30',
                'move_date' => 'nullable|date|'.self::DAY, 'requirements' => 'nullable|string|max:5000', 'source' => 'nullable|string|max:60',
            ]);
            if ($check->fails()) {
                $result['errors'][] = ['row' => $i, 'message' => $check->errors()->first()];

                continue;
            }
            $clean = $check->validated();
            $key = Lead::phoneKey($clean['phone']);
            if (isset($known[$key])) {
                $result['duplicates']++;

                continue;
            }
            $known[$key] = true;
            $source = $sources[mb_strtolower($clean['source'] ?? '')] ?? $data['source_id'] ?? null;
            if (! empty($clean['source']) && ! isset($sources[mb_strtolower($clean['source'])])) {
                $result['sources'][] = $clean['source'];
            }
            unset($clean['source']);
            // Old leads from a file must not all get a message at once.
            Automations::quietly(fn () => Leads::create([...$clean, 'source_id' => $source, 'owner_id' => ($data['assign'] ?? true) ? null : $request->user()->id]));
            $result['added']++;
        }
        $result['sources'] = array_values(array_unique($result['sources']));
        AuditLog::record('imported leads', null, null, "{$result['added']} added");

        return response()->json($result);
    }

    /** Sheets in India write the day first; PHP would read 05/01/2027 as 1 May. */
    private static function sheetDate(mixed $value): mixed
    {
        if (is_string($value) && preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{4}|\d{2})(?:[\sT,]+\d{1,2}:\d{2}.*)?$#', $value, $m)) {
            $year = strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3];

            return checkdate((int) $m[2], (int) $m[1], $year) ? sprintf('%04d-%02d-%02d', $year, $m[2], $m[1]) : 'not a date';
        }

        return $value;
    }

    public function export(Request $request): StreamedResponse
    {
        $query = $this->query($this->filters($request))->with(['stage:id,name', 'source:id,name', 'owner:id,name']);
        AuditLog::record('exported leads', null, null, $query->count().' leads');

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Number', 'Name', 'Phone', 'Email', 'Stage', 'Source', 'Owner', 'From', 'To', 'Size', 'Move date', 'Value', 'Next follow-up', 'Created'], escape: '');
            $query->lazyById(500)->each(fn (Lead $l) => fputcsv($out, array_map($this->cell(...), [
                $l->number, $l->name, $l->phone, $l->email, $l->stage->name, $l->source?->name, $l->owner?->name, $l->pickup_city, $l->drop_city, $l->home_size,
                $l->move_date?->format('Y-m-d'), $l->value_paise / 100, $l->next_follow_up_at?->format('Y-m-d H:i'), $l->created_at->format('Y-m-d H:i'),
            ]), escape: ''));
        }, 'leads-'.date('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    public function saveView(Request $request): RedirectResponse
    {
        $name = $request->validate(['name' => 'required|string|max:60'])['name'];
        SavedView::updateOrCreate(['user_id' => auth()->id(), 'name' => $name], ['filters' => array_filter($this->filters($request))]);

        return back()->with('success', 'Filter saved.');
    }

    public function deleteView(SavedView $view): RedirectResponse
    {
        abort_unless($view->user_id === auth()->id(), 403);
        $view->delete();

        return back();
    }
}
