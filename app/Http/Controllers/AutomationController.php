<?php

namespace App\Http\Controllers;

use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Move;
use App\Models\Stage;
use App\Models\WaTemplate;
use App\Services\AutomationRunner;
use App\Services\Automations;
use App\Services\Mailer;
use App\Services\WhatsApp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AutomationController extends Controller
{
    private const CHOICES = ['is', 'is_not'];

    /** Lead details that a condition can look at, and how they can be compared. */
    private const CONDITIONS = ['source_id' => self::CHOICES, 'stage_id' => self::CHOICES, 'owner_id' => self::CHOICES, 'move_type' => self::CHOICES, 'home_size' => self::CHOICES, 'pickup_city' => self::CHOICES, 'drop_city' => self::CHOICES, 'tag' => self::CHOICES,
        'value_paise' => ['at_least', 'at_most'], 'rating' => ['at_least', 'at_most'], 'booked' => ['is'], 'email' => ['is'], 'move_date' => ['is'], 'owner' => ['is']];

    public function index(): Response
    {
        $runs = AutomationRun::toBase()->selectRaw("automation_id, count(*) as total, sum(status in ('waiting', 'running')) as open, max(created_at) as last")->groupBy('automation_id')->get()->keyBy('automation_id');

        return Inertia::render('Automations/Index', ['triggers' => Automations::TRIGGERS, 'examples' => array_map(fn ($e) => [...array_intersect_key($e, ['key' => 1, 'name' => 1, 'about' => 1])], Automations::examples()),
            'automations' => Automation::orderByDesc('active')->orderBy('name')->get()->map(fn ($a) => [...$a->only('id', 'name', 'trigger', 'settings', 'steps', 'active'), 'total' => (int) ($runs[$a->id]->total ?? 0), 'open' => (int) ($runs[$a->id]->open ?? 0), 'last' => isset($runs[$a->id]) ? \Illuminate\Support\Carbon::parse($runs[$a->id]->last)->toIso8601String() : null])]);
    }

    public function example(string $key): RedirectResponse
    {
        $e = collect(Automations::examples())->firstWhere('key', $key) ?? abort(404);
        $a = Automation::create(['name' => $e['name'], 'trigger' => $e['trigger'], 'settings' => $e['settings'] ?? null, 'conditions' => $e['conditions'] ?? [], 'steps' => $e['steps'], 'stops' => $e['stops'], 'repeats' => $e['repeats'] ?? false, 'active' => false, 'created_by' => auth()->id()]);

        return redirect("/automations/{$a->id}")->with('success', 'The example is added and switched off. Read it, change it, then switch it on.');
    }

    public function edit(?Automation $automation = null): Response
    {
        return Inertia::render('Automations/Edit', [
            'automation' => $automation?->exists ? $automation->only('id', 'name', 'trigger', 'settings', 'conditions', 'steps', 'stops', 'repeats', 'active') : null,
            'triggers' => Automations::TRIGGERS, 'timed' => Automations::TIMED, 'words' => AutomationRunner::WORDS, 'jobStatuses' => Move::STATUSES, 'whatsapp' => WhatsApp::connected(), 'email' => Mailer::connected(),
            'templates' => WaTemplate::where('status', 'APPROVED')->orderBy('name')->get()->reject(fn ($t) => $t->problem())->unique(fn ($t) => $t->auditName())->values()
                ->map(fn ($t) => ['name' => $t->auditName(), 'text' => $t->toScreen()['text'], 'slots' => $t->toScreen()['slots'], 'ready' => ! array_filter($t->slots(), fn ($s) => empty($t->map[$s['key']]['field']))]),
        ]);
    }

    private function data(Request $request): array
    {
        $person = fn (array $words) => function (string $attribute, mixed $value, callable $fail) use ($words) {
            if (! in_array($value, $words, true) && ! \App\Models\User::inCompany()->where('active', true)->whereKey((int) $value)->exists()) {
                $fail('Choose a person.');
            }
        };
        $rules = [
            'name' => 'required|string|max:100', 'trigger' => ['required', Rule::in(array_keys(Automations::TRIGGERS))], 'active' => 'required|boolean', 'repeats' => 'required|boolean',
            'settings' => 'nullable|array', 'settings.stage_id' => ['nullable', $this->own('stages')], 'settings.status' => ['nullable', Rule::in(Move::STATUSES)], 'settings.days' => ['nullable', 'integer', 'between:1,365', Rule::requiredIf(in_array($request->input('trigger'), ['move_date', 'no_activity'], true))],
            'settings.rating' => 'nullable|integer|between:1,5', 'settings.hours' => 'nullable|integer|between:0,720', 'stops' => 'present|array', 'stops.*' => Rule::in(['booked', 'lost', 'replied']),
            'conditions' => 'present|array|max:10', 'conditions.*.field' => ['required', Rule::in(array_keys(self::CONDITIONS))], 'conditions.*.value' => 'required|max:100', 'steps' => 'required|array|min:1|max:20', 'steps.*.do' => ['required', Rule::in(['wait', 'task', 'tell', 'whatsapp', 'email', 'assign', 'stage', 'tag'])],
        ];
        foreach ((array) $request->input('conditions') as $i => $c) {
            $rules["conditions.{$i}.op"] = ['required', Rule::in(self::CONDITIONS[$c['field'] ?? ''] ?? [])];
        }
        foreach ((array) $request->input('steps') as $i => $s) {
            $more = match ($s['do'] ?? '') {
                'wait' => ['amount' => 'required|integer|between:1,365', 'unit' => ['required', Rule::in(['minutes', 'hours', 'days'])]],
                'task' => ['title' => 'required|string|max:150', 'type' => 'required|string|max:40', 'priority' => ['required', Rule::in(['low', 'medium', 'high', 'urgent'])], 'hours' => 'required|integer|between:0,720', 'user' => ['required', $person(['owner'])]],
                'tell' => ['title' => 'required|string|max:150', 'user' => ['required', $person(['owner'])]],
                'whatsapp' => ['template' => 'required|string|max:120', 'values' => 'nullable|array|max:10', 'values.*' => 'nullable|string|max:300'],
                'email' => ['subject' => 'required|string|max:150', 'body' => 'required|string|max:5000'],
                'assign' => ['user' => ['required', $person(['next'])]],
                'stage' => ['stage_id' => ['required', $this->own('stages')], 'lost_reason_id' => [Rule::requiredIf(Stage::whereKey((int) ($s['stage_id'] ?? 0))->value('kind') === 'lost'), 'nullable', $this->own('lost_reasons')]],
                'tag' => ['tag' => 'required|string|max:30'], default => [],
            };
            foreach ($more as $key => $rule) {
                $rules["steps.{$i}.{$key}"] = $rule;
            }
        }
        $data = $request->validate($rules, ['steps.required' => 'Add at least one step.', 'required' => 'Fill this in.', 'steps.*.lost_reason_id.required' => 'Choose why the lead is lost.']);
        // A word that Packo does not know would reach the customer as it stands: "Hello {customer}".
        $wrong = [];
        foreach ($data['steps'] as $i => $s) {
            foreach (\Illuminate\Support\Arr::dot(array_intersect_key($s, array_flip(['title', 'subject', 'body', 'values']))) as $key => $text) {
                if (preg_match_all('/\{(\w+)\}/', (string) $text, $m) && $unknown = array_diff($m[0], array_map(fn ($w) => '{'.$w.'}', array_keys(AutomationRunner::WORDS)))) {
                    $wrong["steps.{$i}.{$key}"] = 'Packo does not know '.implode(', ', array_unique($unknown)).'. The words you can use are listed below the steps.';
                }
            }
        }
        if ($wrong) {
            throw \Illuminate\Validation\ValidationException::withMessages($wrong);
        }
        // A trailing wait does nothing.
        while ($data['steps'] && end($data['steps'])['do'] === 'wait') {
            array_pop($data['steps']);
        }
        if (! $data['steps']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['steps' => 'Add something to do after the wait.']);
        }
        $use = match ($data['trigger']) {
            'stage_changed' => ['stage_id'], 'job_status' => ['status'], 'feedback' => ['rating'], 'move_date', 'no_activity' => ['days'], 'follow_up_missed' => ['hours'], default => [],
        };

        return [...$data, 'steps' => array_values($data['steps']), 'conditions' => array_values($data['conditions']), 'stops' => array_values(array_unique($data['stops'])), 'settings' => array_filter(array_intersect_key($data['settings'] ?? [], array_flip($use)), filled(...))];
    }

    public function save(Request $request, ?Automation $automation = null): RedirectResponse
    {
        $data = $this->data($request);
        $a = $automation?->exists ? $automation : new Automation(['created_by' => auth()->id()]);
        // Things from before it was switched on, or before it got another start, do not count.
        $fresh = $data['active'] && (! $a->active || $a->trigger !== $data['trigger'] || ($a->settings ?? []) != $data['settings']);
        $was = $a->active;
        $a->fill([...$data, ...($fresh ? ['activated_at' => now()] : [])])->save();
        if ($was && ! $a->active) {
            AutomationRunner::stopAll($a, 'The automation was switched off.');
        }

        return redirect('/automations')->with('success', $a->active ? 'Saved and switched on.' : 'Saved. It is switched off.');
    }

    public function active(Request $request, Automation $automation): RedirectResponse
    {
        $on = $request->validate(['active' => 'required|boolean'])['active'];
        if ((bool) $on !== $automation->active) {
            $automation->update(['active' => $on] + ($on ? ['activated_at' => now()] : []));
        }
        if (! $on) {
            AutomationRunner::stopAll($automation, 'The automation was switched off.');
        }

        return back()->with('success', $on ? "\"{$automation->name}\" is switched on." : "\"{$automation->name}\" is switched off, and what it was doing has stopped.");
    }

    public function destroy(Automation $automation): RedirectResponse
    {
        $automation->delete();

        return redirect('/automations')->with('success', 'Automation deleted.');
    }

    public function runs(Request $request): Response
    {
        $f = $request->validate(['automation' => 'nullable|integer', 'status' => ['nullable', Rule::in(['waiting', 'done', 'stopped'])]]);
        $page = AutomationRun::with(['automation:id,name', 'lead:id,number,name', 'log:id,automation_run_id,position,result,detail,created_at'])->when($f['automation'] ?? null, fn ($q, $v) => $q->where('automation_id', $v))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->whereIn('status', $v === 'waiting' ? ['waiting', 'running'] : [$v]))->latest()->latest('id')->paginate(25);

        return Inertia::render('Automations/Runs', ['filters' => (object) $f, 'automations' => Automation::orderBy('name')->get(['id', 'name']),
            'runs' => $this->page($page, fn ($r) => [...$r->only('id', 'status', 'note', 'position', 'next_at', 'created_at', 'automation', 'lead', 'log'), 'steps' => array_column($r->steps, 'do')])]);
    }

    public function stop(AutomationRun $run): RedirectResponse
    {
        AutomationRun::whereKey($run->id)->whereIn('status', ['waiting', 'running'])->update(['status' => 'stopped', 'note' => 'Stopped by '.auth()->user()->name.'.', 'next_at' => null]);

        return back()->with('success', 'Stopped.');
    }
}
