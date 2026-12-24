<?php

namespace App\Http\Controllers;

use App\Models\Bot;
use App\Models\BotRun;
use App\Models\User;
use App\Services\BotFlow;
use App\Services\LeadDetails;
use App\Services\WhatsApp;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BotController extends Controller
{
    public function index(): Response
    {
        $bots = Bot::withCount(['runs', 'runs as running' => fn ($q) => $q->whereNull('ended_at'), 'runs as to_person' => fn ($q) => $q->where('ended_reason', 'flow'), 'runs as unanswered' => fn ($q) => $q->where('ended_reason', 'no_answer')])->orderBy('name')->get();

        return Inertia::render('Bots/Index', ['whatsapp' => WhatsApp::connected(), 'bots' => $bots->map(fn ($b) => [...$b->only('id', 'name', 'starts', 'keywords', 'active', 'runs_count', 'running', 'to_person', 'unanswered'), 'steps' => count($b->steps), 'problems' => count(BotFlow::problems($b->steps))])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => 'required|string|max:80', 'example' => 'boolean']);
        $bot = Bot::create(['name' => $data['name'], 'starts' => 'new_chat', 'keywords' => [], 'steps' => ($data['example'] ?? false) ? self::example() : [['id' => 's1', 'type' => 'message', 'text' => 'Hello {name}, thank you for writing to {company}.', 'next' => null]]]);

        return redirect("/bots/{$bot->id}");
    }

    public function show(Bot $bot): Response
    {
        return Inertia::render('Bots/Edit', ['bot' => $bot->only('id', 'name', 'starts', 'keywords', 'active', 'steps'), 'problems' => BotFlow::problems($bot->steps), 'fields' => LeadDetails::FIELDS, 'whatsapp' => WhatsApp::connected(), 'running' => BotRun::where('bot_id', $bot->id)->whereNull('ended_at')->count()]);
    }

    /** Only the keys each kind of step uses are kept. */
    private function steps(Request $request): array
    {
        $rows = $request->validate([
            'steps' => 'present|array|max:60', 'steps.*.id' => ['required', 'string', 'regex:/^s\d{1,6}$/', 'distinct'], 'steps.*.type' => ['required', Rule::in(BotFlow::TYPES)],
            'steps.*.text' => 'required_if:steps.*.type,message,question|nullable|string|max:1000', 'steps.*.next' => 'nullable|string|max:10',
            'steps.*.buttons' => 'nullable|array|max:3', 'steps.*.buttons.*.label' => 'required|string|max:20', 'steps.*.buttons.*.next' => 'nullable|string|max:10',
            'steps.*.field' => ['nullable', 'string', Rule::in([...array_keys(LeadDetails::FIELDS), 'answer'])], 'steps.*.test' => ['nullable', Rule::in(BotFlow::TESTS)], 'steps.*.value' => 'nullable|string|max:100',
            'steps.*.yes' => 'nullable|string|max:10', 'steps.*.no' => 'nullable|string|max:10', 'steps.*.tag' => 'required_if:steps.*.type,tag|nullable|string|max:30',
            'steps.*.user' => ['nullable', 'integer', $this->own('users')->where('active', true)], 'steps.*.minutes' => 'required_if:steps.*.type,wait|nullable|integer|between:1,1200',
        ], [
            'steps.*.text.required_if' => 'Write the message.', 'steps.*.buttons.*.label.required' => 'Every button needs a word on it.', 'steps.*.buttons.*.label.max' => 'WhatsApp allows 20 letters on a button.',
            'steps.*.buttons.max' => 'WhatsApp allows three buttons.', 'steps.*.tag.required_if' => 'Write the tag.', 'steps.*.minutes.required_if' => 'Enter the minutes.', 'steps.*.minutes.between' => 'Wait between 1 and 1,200 minutes. WhatsApp closes the chat after 24 hours.',
        ])['steps'];
        foreach ($rows as $i => $s) {
            $labels = array_map(fn ($b) => mb_strtolower(trim($b['label'])), $s['buttons'] ?? []);
            if (count($labels) !== count(array_unique($labels))) {
                throw ValidationException::withMessages(["steps.{$i}.buttons" => 'Two buttons have the same word.']);
            }
        }
        $keys = ['message' => ['text', 'next'], 'question' => ['text', 'buttons', 'field', 'next'], 'branch' => ['field', 'test', 'value', 'yes', 'no'], 'tag' => ['tag', 'next'], 'assign' => ['user', 'next'], 'person' => ['text'], 'wait' => ['minutes', 'next'], 'end' => ['text']];

        return array_values(array_map(function ($s) use ($keys) {
            $clean = ['id' => $s['id'], 'type' => $s['type']];
            foreach ($keys[$s['type']] as $k) {
                $clean[$k] = $s[$k] ?? null;
            }
            if ($s['type'] === 'question') {
                $clean['field'] = $clean['field'] === 'answer' ? null : $clean['field'];
                $clean['buttons'] = array_map(fn ($b) => ['label' => trim($b['label']), 'next' => $b['next'] ?? null], array_values($clean['buttons'] ?? []));
            }
            if ($s['type'] === 'branch') {
                $clean['field'] ??= 'answer';
                $clean['test'] ??= 'filled';
            }

            return $clean;
        }, $rows));
    }

    public function update(Request $request, Bot $bot): RedirectResponse
    {
        $data = $request->validate(['name' => 'required|string|max:80', 'starts' => ['required', Rule::in(['new_chat', 'keyword'])], 'keywords' => 'array|max:20', 'keywords.*' => 'string|max:40']);
        $data['steps'] = $this->steps($request);
        $data['keywords'] = array_values(array_unique(array_filter(array_map('trim', $data['keywords'] ?? []))));
        $bot->fill($data);
        if ($bot->active && $why = $this->unfit($bot)) {
            $bot->active = false;
            $bot->save();

            return back()->with('error', "Saved, but switched off: {$why}");
        }
        $bot->save();

        return back()->with('success', 'Flow saved.');
    }

    public function active(Request $request, Bot $bot): RedirectResponse
    {
        $on = $request->validate(['active' => 'required|boolean'])['active'];
        if ($on && $why = $this->unfit($bot)) {
            return back()->with('error', $why);
        }
        $bot->update(['active' => $on]);

        return back()->with('success', $on ? 'The flow is on.' : 'The flow is off. Chats that already started continue to their end.');
    }

    /** Why this flow cannot be switched on. */
    private function unfit(Bot $bot): ?string
    {
        if ($p = BotFlow::problems($bot->steps)) {
            return $p[0]['text'];
        }
        if ($bot->starts === 'keyword' && ! $bot->keywords) {
            return 'Enter at least one word that starts this flow.';
        }
        $other = $bot->starts === 'new_chat' ? Bot::where(['active' => true, 'starts' => 'new_chat'])->whereKeyNot($bot->id)->value('name') : null;

        return $other ? "\"{$other}\" already starts for new chats. Switch it off first." : null;
    }

    public function destroy(Bot $bot): RedirectResponse
    {
        $bot->delete();

        return redirect('/bots')->with('success', 'Flow deleted.');
    }

    /** Works on half-finished steps too: what is missing is part of the answer. */
    public function check(Request $request): JsonResponse
    {
        $steps = $request->validate(['steps' => 'present|array|max:60', 'steps.*' => 'array', 'steps.*.id' => 'required|string|max:10|distinct', 'steps.*.type' => ['required', Rule::in(BotFlow::TYPES)], 'steps.*.buttons' => 'nullable|array|max:3', 'steps.*.buttons.*' => 'array',
            ...array_fill_keys(array_map(fn ($k) => "steps.*.{$k}", ['text', 'next', 'test', 'value', 'yes', 'no', 'tag', 'buttons.*.label', 'buttons.*.next']), 'nullable|string'), 'steps.*.minutes' => 'nullable|integer'])['steps'];

        return response()->json(BotFlow::problems($steps));
    }

    /** The test chat: the same rules as a real chat, with nothing saved and nothing sent. */
    public function test(Request $request): JsonResponse
    {
        $steps = $this->steps($request);
        $in = $request->validate(['state' => 'nullable|array', 'state.step' => 'nullable|string|max:10', 'state.waiting' => 'nullable|string|max:10', 'state.tries' => 'integer|between:0,10', 'state.count' => 'integer|between:0,1000', 'state.answer' => 'nullable|string|max:1000',
            'known' => 'nullable|array', 'known.*' => 'nullable', 'answer' => 'nullable|string|max:1000']);
        $state = $in['state'] ?? BotFlow::start($steps);
        $known = array_filter(array_intersect_key($in['known'] ?? [], LeadDetails::FIELDS), 'is_scalar');
        $answer = $in['answer'] ?? null;
        $names = $request->user() ? User::inCompany()->pluck('name', 'id') : [];
        $out = [];
        do {
            [$state, $effects] = BotFlow::step($steps, $state, $known + ['name' => 'Asha', 'company' => app(Tenant::class)->company()->name], $answer);
            $answer = null;
            foreach ($effects as $e) {
                if ($e['do'] === 'save') {
                    $known[$e['field']] = $e['value'];
                }
                $out[] = match ($e['do']) {
                    'say' => ['text' => $e['text'], 'buttons' => $e['buttons']],
                    'save' => ['note' => 'Saves '.LeadDetails::FIELDS[$e['field']].': '.LeadDetails::show($e['value'])], 'tag' => ['note' => "Adds the tag {$e['tag']}"],
                    'assign' => ['note' => $e['user'] ? 'Gives the lead to '.($names[$e['user']] ?? 'a colleague') : 'Gives the lead to the next person in turn'],
                    'wait' => ['note' => "Waits {$e['minutes']} minutes"], 'end' => ['note' => 'The flow ends here'],
                    'person' => ['note' => match ($e['reason']) { 'stuck' => 'The flow has too many steps or a missing link, so a person takes over', 'not_understood' => 'The answer did not fit three times, so a person takes over', default => 'A person takes over here' }],
                };
            }
            // Waiting times are skipped in the test.
            $on = $state['waiting'] === null || $state['waiting'] === 'time';
        } while ($on && $state['count'] <= BotFlow::MOST_STEPS);

        return response()->json(['out' => $out, 'state' => $state, 'known' => (object) $known, 'over' => $state['waiting'] === 'over']);
    }

    /** A working flow to start from. */
    private static function example(): array
    {
        $ask = fn (string $id, string $text, ?string $field, ?string $next, array $buttons = []) => ['id' => $id, 'type' => 'question', 'text' => $text, 'field' => $field, 'next' => $buttons ? null : $next, 'buttons' => $buttons];
        $all = fn (array $labels, string $next) => array_map(fn ($l) => ['label' => $l, 'next' => $next], $labels);

        return [
            ['id' => 's1', 'type' => 'message', 'text' => 'Hello {name}, thank you for writing to {company}. This is an automatic assistant. A few questions will help us plan your move.', 'next' => 's2'],
            $ask('s2', 'What do you need?', null, null, [['label' => 'Shift my home', 'next' => 's3'], ['label' => 'Shift an office', 'next' => 's3'], ['label' => 'Talk to a person', 'next' => 's11']]),
            $ask('s3', 'Which city are you moving from?', 'pickup_city', 's4'),
            $ask('s4', 'Which city are you moving to?', 'drop_city', 's5'),
            $ask('s5', 'On which date do you want to move? For example 15 January.', 'move_date', 's6'),
            $ask('s6', 'How big is the place?', 'home_size', null, $all(['1 BHK', '2 BHK', '3 BHK'], 's7')),
            $ask('s7', 'On which floor is it now? Write 0 for the ground floor.', 'pickup_floor', 's8'),
            $ask('s8', 'Is there a lift?', 'pickup_lift', null, $all(['Yes', 'No'], 's9')),
            $ask('s9', 'Any special items, such as a car, a piano or a fish tank?', 'special_items', 's10'),
            ['id' => 's10', 'type' => 'tag', 'tag' => 'WhatsApp details', 'next' => 's11'],
            ['id' => 's11', 'type' => 'person', 'text' => 'Thank you. A colleague will continue here.'],
        ];
    }
}
