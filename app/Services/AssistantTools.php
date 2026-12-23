<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Move;
use App\Models\Payment;
use App\Models\Quotation;
use App\Models\Stage;
use App\Models\Task;
use App\Models\User;
use App\Models\WaChat;
use App\Support\India;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * What the staff assistant can look up. Every tool only reads, sees exactly what this person may see on the screens, and returns
 * a limited number of rows. "propose_action" changes nothing: it makes a button that the person may press.
 */
class AssistantTools
{
    private const ROWS = 15;

    /** Characters one tool may return. */
    private const SIZE = 14000;

    public const ACTIONS = ['note' => 'Add a note', 'task' => 'Add a task', 'follow_up' => 'Set the next follow-up', 'stage' => 'Move to another stage', 'whatsapp' => 'Send on WhatsApp', 'email' => 'Send by email'];

    /** @var array<int, array{lead_id: int, type: string, data: array}> */
    public array $proposals = [];

    public function __construct(private User $user) {}

    public function definitions(): array
    {
        $null = fn (string $type, string $about) => ['type' => [$type, 'null'], 'description' => $about];
        $enum = fn (array $values, string $about) => ['anyOf' => [['type' => 'string', 'enum' => $values], ['type' => 'null']], 'description' => $about];
        $tool = fn (string $name, string $about, array $p) => ['name' => $name, 'description' => $about, 'strict' => true,
            'input_schema' => ['type' => 'object', 'properties' => $p, 'required' => array_keys($p), 'additionalProperties' => false]];
        $text = $null('string', 'Customer name, phone number or record number');
        $from = $null('string', 'First day, YYYY-MM-DD');
        $to = $null('string', 'Last day, YYYY-MM-DD');

        return [
            $tool('find_leads', 'Search and count leads. Use it for any question about leads or customers, and to get the lead_id that other tools need. Returns the total number, their total value and the first '.self::ROWS.' leads.', [
                'text' => $text, 'stage' => $null('string', 'Stage name'), 'city' => $null('string', 'Pickup or drop city'), 'owner' => $null('string', '"me", "none", or a colleague\'s name'),
                'follow_up' => $enum(['overdue', 'today', 'next_7_days'], 'When the next follow-up is due'), 'created_from' => $from, 'created_to' => $to, 'move_from' => $from, 'move_to' => $to,
                'sort' => $enum(['newest', 'follow_up', 'move_date', 'value'], 'Order of the rows')]),
            $tool('lead_details', 'Everything about one lead: move details, recent activity, tasks, quotations, jobs, invoices and payments. Use it before you summarise a lead or draft a message for it.', [
                'lead_id' => ['type' => 'integer', 'description' => 'lead_id from another tool']]),
            $tool('find_quotations', 'Search and count quotations. Returns the total number, their total amount and the first '.self::ROWS.'.', [
                'text' => $text, 'status' => $enum(['draft', 'sent', 'accepted', 'rejected', 'expired'], 'Status'), 'created_from' => $from, 'created_to' => $to]),
            $tool('find_jobs', 'Search and count moving jobs with their loading and delivery dates.', [
                'text' => $text, 'status' => $enum(Move::STATUSES, 'Status'), 'loading_from' => $from, 'loading_to' => $to]),
            $tool('find_invoices', 'Search and count invoices. Use status "unpaid" for money customers still owe and "overdue" for what is late.', [
                'text' => $text, 'status' => $enum(['draft', 'unpaid', 'overdue', 'paid'], 'Status'), 'issued_from' => $from, 'issued_to' => $to]),
            $tool('find_payments', 'Search and add up money received and refunded.', ['text' => $text, 'received_from' => $from, 'received_to' => $to]),
            $tool('my_tasks', 'Open tasks of the person who is asking.', ['due' => $enum(['late', 'today', 'next_7_days'], 'When they are due')]),
            $tool('propose_action', 'Prepare a change or a message for one lead. It is not carried out: the person sees it with a button and decides. Use it when they ask you to note, plan, change, write or send something. Call it once for each action.', [
                'lead_id' => ['type' => 'integer', 'description' => 'lead_id from another tool'],
                'action' => ['type' => 'string', 'enum' => array_keys(self::ACTIONS)],
                'text' => $null('string', 'The note, the task title, or the full message to the customer'), 'subject' => $null('string', 'Email subject'),
                'when' => $null('string', 'For task and follow_up: Indian time as YYYY-MM-DD HH:MM'), 'stage' => $null('string', 'For stage: the stage name')]),
        ];
    }

    /** @return array{0: string, 1: bool} the result as JSON, and whether it is an error */
    public function run(string $name, array $in): array
    {
        try {
            $in = Validator::make($in, [
                ...array_fill_keys(['status', 'sort', 'follow_up', 'due', 'action'], 'nullable|string|max:20'), 'when' => 'nullable|string|max:40', 'subject' => 'nullable|string|max:200', 'text' => 'nullable|string|max:10000', 'lead_id' => 'sometimes|integer', 'stage' => 'nullable|string|max:60', 'city' => 'nullable|string|max:80', 'owner' => 'nullable|string|max:120',
                'created_from' => 'nullable|date_format:Y-m-d', 'created_to' => 'nullable|date_format:Y-m-d', 'move_from' => 'nullable|date_format:Y-m-d', 'move_to' => 'nullable|date_format:Y-m-d',
                'loading_from' => 'nullable|date_format:Y-m-d', 'loading_to' => 'nullable|date_format:Y-m-d', 'issued_from' => 'nullable|date_format:Y-m-d', 'issued_to' => 'nullable|date_format:Y-m-d',
                'received_from' => 'nullable|date_format:Y-m-d', 'received_to' => 'nullable|date_format:Y-m-d',
            ])->validate();
            $result = match ($name) {
                'find_leads' => $this->leads($in), 'lead_details' => $this->details($this->lead($in['lead_id'] ?? 0)), 'find_quotations' => $this->quotations($in), 'find_jobs' => $this->jobs($in),
                'find_invoices' => $this->invoices($in), 'find_payments' => $this->payments($in), 'my_tasks' => $this->tasks($in), 'propose_action' => $this->propose($in),
                default => throw ValidationException::withMessages(['tool' => 'There is no such tool.']),
            };
        } catch (ValidationException $e) {
            return [json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE), true];
        }
        $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return [strlen($json) > self::SIZE ? mb_strcut($json, 0, self::SIZE).'... (cut because it is long; ask for less)' : $json, false];
    }

    /** A lead that this person may see. The same answer for a hidden lead and one that does not exist. */
    private function lead(int $id): Lead
    {
        return Lead::visibleTo($this->user)->with(['stage:id,name', 'source:id,name', 'owner:id,name'])->find($id) ?? throw ValidationException::withMessages(['lead_id' => 'There is no such lead.']);
    }

    /** The same rule as Controller::visible(): records of leads this person may see. */
    private function visible(Builder $q): Builder
    {
        return $this->user->seesAll() ? $q : $q->whereIn('lead_id', Lead::visibleTo($this->user)->select('id'));
    }

    private function match(Builder $q, string $term): void
    {
        $like = '%'.addcslashes(trim($term), '%_\\').'%';
        $digits = preg_replace('/\D/', '', $term);
        $q->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('company_name', 'like', $like)
            ->when(strlen($digits) >= 5, fn ($q) => $q->orWhere('phone_key', 'like', '%'.substr($digits, -10).'%'))
            ->when($digits !== '' && strlen($digits) < 9, fn ($q) => $q->orWhere('number', (int) $digits)));
    }

    /** Records that have a number of their own and belong to a lead. */
    private function matchRecord(Builder $q, ?string $term): Builder
    {
        return $q->when(trim((string) $term) !== '', fn ($q) => $q->where(fn ($q) => $q->where('number', 'like', '%'.addcslashes(trim($term), '%_\\').'%')->orWhereHas('lead', fn ($q) => $this->match($q, $term))));
    }

    private function between(Builder $q, string $column, ?string $from, ?string $to): Builder
    {
        return $q->when($from, fn ($q) => $q->where($column, '>=', $from))->when($to, fn ($q) => $q->where($column, '<', Carbon::parse($to)->addDay()->toDateString()));
    }

    private function leads(array $in): array
    {
        $q = Lead::visibleTo($this->user);
        if (trim((string) ($in['text'] ?? '')) !== '') {
            $this->match($q, $in['text']);
        }
        if ($in['stage'] ?? null) {
            $q->where('stage_id', $this->stage($in['stage'])->id);
        }
        if ($in['city'] ?? null) {
            $city = '%'.addcslashes($in['city'], '%_\\').'%';
            $q->where(fn ($q) => $q->where('pickup_city', 'like', $city)->orWhere('drop_city', 'like', $city));
        }
        if ($owner = $in['owner'] ?? null) {
            match (mb_strtolower($owner)) {
                'me' => $q->where('owner_id', $this->user->id), 'none' => $q->whereNull('owner_id'),
                default => $q->whereIn('owner_id', User::inCompany()->where('name', 'like', '%'.addcslashes($owner, '%_\\').'%')->select('id')),
            };
        }
        match ($in['follow_up'] ?? null) {
            'overdue' => $q->where('next_follow_up_at', '<', now()), 'today' => $q->whereBetween('next_follow_up_at', [today(), now()->endOfDay()]),
            'next_7_days' => $q->whereBetween('next_follow_up_at', [now(), now()->addDays(7)]), default => null,
        };
        $this->between($q, 'created_at', $in['created_from'] ?? null, $in['created_to'] ?? null);
        $this->between($q, 'move_date', $in['move_from'] ?? null, $in['move_to'] ?? null);
        [$column, $way] = ['follow_up' => ['next_follow_up_at', 'asc'], 'move_date' => ['move_date', 'asc'], 'value' => ['value_paise', 'desc']][$in['sort'] ?? ''] ?? ['created_at', 'desc'];

        return $this->total($q, 'value_paise') + ['leads' => (clone $q)->with(['stage:id,name', 'owner:id,name'])->when($way === 'asc', fn ($q) => $q->orderByRaw("{$column} is null"))->orderBy($column, $way)->orderByDesc('id')->limit(self::ROWS)
            ->get(['id', 'number', 'name', 'phone', 'stage_id', 'owner_id', 'value_paise', 'pickup_city', 'drop_city', 'home_size', 'move_date', 'next_follow_up_at', 'created_at'])->map(fn ($l) => array_filter([
                'lead_id' => $l->id, 'number' => $l->number, 'link' => "/leads/{$l->id}", 'name' => $l->name, 'phone' => $l->phone, 'stage' => $l->stage?->name, 'owner' => $l->owner?->name ?? 'none',
                'value' => $l->value_paise ? India::money($l->value_paise) : null, 'from' => $l->pickup_city, 'to' => $l->drop_city, 'size' => $l->home_size, 'move_date' => $l->move_date?->toDateString(),
                'next_follow_up' => $l->next_follow_up_at?->format('Y-m-d H:i'), 'created' => $l->created_at->toDateString()]))->all()];
    }

    private function total(Builder $q, string $sum): array
    {
        $t = (clone $q)->toBase()->selectRaw("count(*) as n, coalesce(sum({$sum}), 0) as s")->first();

        return ['total_found' => (int) $t->n, 'total_amount' => India::money((int) $t->s), 'shown' => min(self::ROWS, (int) $t->n)];
    }

    /** Also used for the lead summary. */
    public function details(Lead $lead): array
    {
        $lead->loadMissing(['stage:id,name', 'source:id,name', 'owner:id,name']);
        $short = fn (?string $s, int $n = 400) => $s === null ? null : mb_substr($s, 0, $n);

        return [
            'lead_id' => $lead->id, 'link' => "/leads/{$lead->id}", 'number' => $lead->number, 'stage' => $lead->stage?->name, 'owner' => $lead->owner?->name ?? 'none', 'source' => $lead->source?->name,
            'customer' => ['name' => $lead->name, 'phone' => $lead->phone, 'email' => $lead->email, 'company' => $lead->company_name, 'do_not_call' => $lead->do_not_call],
            'move' => ['type' => $lead->move_type, 'from' => $lead->address('pickup'), 'from_floor' => $lead->pickup_floor, 'from_lift' => $lead->pickup_lift, 'to' => $lead->address('drop'), 'to_floor' => $lead->drop_floor, 'to_lift' => $lead->drop_lift,
                'size' => $lead->home_size, 'date' => $lead->move_date?->toDateString(), 'requirements' => $short($lead->requirements, 1000)],
            'value' => India::money($lead->value_paise), 'created' => $lead->created_at->toDateString(), 'next_follow_up' => $lead->next_follow_up_at?->format('Y-m-d H:i'), 'tags' => $lead->tags ?? [],
            'recent_activity' => $lead->activities()->latest('created_at')->latest('id')->limit(20)->get(['id', 'type', 'body', 'created_at'])->map(fn ($a) => $a->created_at->format('Y-m-d H:i').' '.$a->type.': '.$short($a->body, 300))->all(),
            'open_tasks' => $lead->tasks()->where('status', 'pending')->orderBy('due_at')->limit(10)->get(['id', 'title', 'due_at'])->map(fn ($t) => $t->due_at->format('Y-m-d H:i').' '.$t->title)->all(),
            'quotations' => $lead->quotations()->latest('id')->limit(5)->get()->map(fn ($x) => $this->quotation($x))->all(),
            'jobs' => $lead->moves()->latest('id')->limit(5)->get()->map(fn ($x) => $this->job($x))->all(),
            'invoices' => $lead->invoices()->latest('id')->limit(5)->get()->map(fn ($x) => $this->invoice($x))->all(),
            'payments' => $lead->payments()->whereNull('voided_at')->latest('id')->limit(10)->get()->map(fn ($x) => $this->payment($x))->all(),
        ];
    }

    private function quotation(Quotation $q): array
    {
        return ['number' => $q->label(), 'link' => "/quotations/{$q->id}", 'status' => $q->isExpired() ? 'expired' : $q->status, 'amount' => India::money($q->total_paise), 'date' => $q->issue_date->toDateString(),
            'valid_until' => $q->valid_until->toDateString(), 'opened_by_customer' => $q->viewed_at?->format('Y-m-d H:i')];
    }

    private function job(Move $m): array
    {
        return ['number' => $m->number, 'link' => "/jobs/{$m->id}", 'status' => $m->status, 'loading' => $m->loading_date?->toDateString(), 'delivery' => $m->delivery_date?->toDateString(), 'vehicle' => $m->vehicle_number];
    }

    private function invoice(Invoice $i): array
    {
        return ['number' => $i->number ?? 'draft', 'link' => "/invoices/{$i->id}", 'type' => $i->type, 'status' => $i->paymentStatus(), 'amount' => India::money($i->total_paise), 'still_owed' => India::money($i->balance_paise),
            'date' => $i->issue_date->toDateString(), 'due' => $i->due_date?->toDateString()];
    }

    private function payment(Payment $p): array
    {
        return ['number' => $p->number, 'kind' => $p->kind, 'amount' => India::money($p->amount_paise), 'mode' => $p->mode, 'date' => $p->received_on->toDateString()];
    }

    /** Rows of a record type together with the customer they belong to. */
    private function rows(Builder $q, callable $map): array
    {
        return (clone $q)->with('lead:id,name')->limit(self::ROWS)->get()->map(fn ($r) => ['lead_id' => $r->lead_id, 'customer' => $r->lead?->name] + $map($r))->all();
    }

    private function quotations(array $in): array
    {
        $q = $this->between($this->matchRecord($this->visible(Quotation::query()), $in['text'] ?? null), 'created_at', $in['created_from'] ?? null, $in['created_to'] ?? null);
        match ($in['status'] ?? null) {
            null => $q->where('status', '!=', 'superseded'), 'expired' => $q->whereIn('status', ['draft', 'sent'])->where('valid_until', '<', today()->toDateString()),
            'draft', 'sent' => $q->where('status', $in['status'])->where('valid_until', '>=', today()->toDateString()), default => $q->where('status', $in['status']),
        };

        return $this->total($q, 'total_paise') + ['quotations' => $this->rows($q->latest('id'), $this->quotation(...))];
    }

    private function jobs(array $in): array
    {
        $q = $this->between($this->matchRecord($this->visible(Move::query()), $in['text'] ?? null), 'loading_date', $in['loading_from'] ?? null, $in['loading_to'] ?? null)
            ->when($in['status'] ?? null, fn ($q, $v) => $q->where('status', $v));
        $n = (clone $q)->count();

        return ['total_found' => $n, 'shown' => min(self::ROWS, $n), 'jobs' => $this->rows($q->orderByRaw('loading_date is null')->orderByDesc('loading_date'), $this->job(...))];
    }

    private function invoices(array $in): array
    {
        $q = $this->between($this->matchRecord($this->visible(Invoice::where('type', 'invoice')), $in['text'] ?? null), 'issue_date', $in['issued_from'] ?? null, $in['issued_to'] ?? null);
        match ($in['status'] ?? null) {
            'draft' => $q->where('status', 'draft'), 'paid' => $q->where('status', 'issued')->where('balance_paise', '<=', 0), 'unpaid' => $q->where('status', 'issued')->where('balance_paise', '>', 0),
            'overdue' => $q->where('status', 'issued')->where('balance_paise', '>', 0)->where('due_date', '<', today()->toDateString()), default => null,
        };

        return $this->total($q, 'total_paise') + ['still_owed' => India::money((int) (clone $q)->where('status', 'issued')->where('balance_paise', '>', 0)->sum('balance_paise')), 'invoices' => $this->rows($q->latest('id'), $this->invoice(...))];
    }

    private function payments(array $in): array
    {
        $q = $this->between($this->matchRecord($this->visible(Payment::whereNull('voided_at')), $in['text'] ?? null), 'received_on', $in['received_from'] ?? null, $in['received_to'] ?? null);
        $sum = fn (string $kind) => India::money((int) (clone $q)->where('kind', $kind)->sum('amount_paise'));

        return ['total_found' => (clone $q)->count(), 'received' => $sum('receipt'), 'refunded' => $sum('refund'), 'payments' => $this->rows($q->latest('received_on')->latest('id'), $this->payment(...))];
    }

    private function tasks(array $in): array
    {
        $q = Task::where(['assignee_id' => $this->user->id, 'status' => 'pending']);
        match ($in['due'] ?? null) {
            'late' => $q->where('due_at', '<', now()), 'today' => $q->whereBetween('due_at', [today(), now()->endOfDay()]), 'next_7_days' => $q->whereBetween('due_at', [now(), now()->addDays(7)]), default => null,
        };

        return ['total_found' => (clone $q)->count(), 'tasks' => $q->with('lead:id,name')->orderBy('due_at')->limit(self::ROWS)->get()->map(fn ($t) => ['title' => $t->title, 'due' => $t->due_at->format('Y-m-d H:i'), 'priority' => $t->priority,
            'customer' => $t->lead?->name, 'lead_id' => $t->lead_id])->all()];
    }

    private function stage(string $name): Stage
    {
        return Stage::whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])->first()
            ?? throw ValidationException::withMessages(['stage' => 'There is no such stage. The stages are: '.Stage::orderBy('position')->pluck('name')->implode(', ').'.']);
    }

    private function propose(array $in): array
    {
        if (count($this->proposals) >= 5) {
            throw ValidationException::withMessages(['action' => 'At most five actions at a time.']);
        }
        $lead = $this->lead($in['lead_id'] ?? 0);
        $data = array_filter(['text' => $in['text'] ?? null, 'subject' => $in['subject'] ?? null, 'when' => $in['when'] ?? null, 'stage' => $in['stage'] ?? null], fn ($v) => $v !== null && $v !== '');
        $type = (string) ($in['action'] ?? '');
        $data = self::check($type, $data);
        if ($type === 'stage') {
            $stage = $this->stage($data['stage']);
            if ($stage->kind === 'lost') {
                throw ValidationException::withMessages(['stage' => 'A lead is marked as lost on its own page, because a reason must be chosen there.']);
            }
            $data['stage'] = $stage->name;
        }
        $this->proposals[] = ['lead_id' => $lead->id, 'type' => $type, 'data' => $data];

        return ['ok' => true, 'note' => 'The person now sees this with a button. It has not been carried out.'];
    }

    /** The same checks when a change is proposed and again when the button is pressed. */
    public static function check(string $type, array $data): array
    {
        $rules = [
            'note' => ['text' => 'required|string|max:5000'], 'task' => ['text' => 'required|string|max:160', 'when' => 'required|date|after:-1 hour|before:+2 years'],
            'follow_up' => ['when' => 'required|date|after:now|before:+2 years'], 'stage' => ['stage' => 'required|string|max:60'],
            'whatsapp' => ['text' => 'required|string|max:3000'], 'email' => ['subject' => 'required|string|max:200', 'text' => 'required|string|max:10000'],
        ];
        Validator::make(['action' => $type], ['action' => ['required', Rule::in(array_keys(self::ACTIONS))]])->validate();

        return Validator::make($data, $rules[$type], [], ['text' => 'text', 'when' => 'date and time'])->validate();
    }

    /** Carry out a change after the person pressed its button. Permission is checked again, because it may have changed since. */
    public function carryOut(string $type, int $leadId, array $data): string
    {
        $lead = $this->lead($leadId);
        $data = self::check($type, $data);
        switch ($type) {
            case 'note':
                $lead->log('note', $data['text']);

                return 'The note is saved.';
            case 'task':
                $task = Task::create(['lead_id' => $lead->id, 'assignee_id' => $this->user->id, 'created_by' => $this->user->id, 'title' => $data['text'], 'type' => 'Follow up', 'due_at' => Carbon::parse($data['when'])]);
                $lead->log('task', 'Task added: '.$task->title);

                return 'The task is added.';
            case 'follow_up':
                $lead->update(['next_follow_up_at' => Carbon::parse($data['when'])]);

                return 'The next follow-up is set.';
            case 'stage':
                Leads::moveTo($lead, $this->stage($data['stage']));

                return 'The lead is moved to '.$data['stage'].'.';
            case 'whatsapp':
                $chat = WaChat::visibleTo($this->user)->where('lead_id', $lead->id)->latest('last_message_at')->first();
                if (! $chat?->open()) {
                    throw ValidationException::withMessages(['text' => 'WhatsApp allows a free message only within 24 hours after the customer last wrote. Copy the text, or send a template from the chat.']);
                }
                app(Sender::class)->text($chat, $data['text'], 'person');

                return 'The WhatsApp message is sent.';
            default:
                if (! $lead->email) {
                    throw ValidationException::withMessages(['text' => 'This lead has no email address.']);
                }
                if (! Mailer::send($lead, $data['subject'], $data['text'])) {
                    throw ValidationException::withMessages(['text' => 'The email was not sent. Check that email is connected on the Connections page.']);
                }

                return 'The email is sent.';
        }
    }
}
