<?php

namespace App\Services;

use App\Models\Call;
use App\Models\CallHold;
use App\Models\CallListItem;
use App\Models\Lead;
use App\Models\Stage;
use App\Models\Task;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Decides who a person calls next. The queue is worked out fresh each time from tasks, follow-ups, new leads,
 * quotations and call lists, so nothing has to be filled in the night before. A lead is held for one person while
 * they call, and leads marked "do not call" never come up.
 */
class CallQueue
{
    /** In the order they come up. */
    public const KINDS = ['missed', 'callback', 'new', 'follow_up', 'list', 'quotation'];

    public const RESULTS = ['interested', 'call_back', 'not_interested', 'do_not_call', 'wrong_number', 'no_answer', 'busy', 'switched_off'];

    private const HOLD_MINUTES = 20;

    private const TRIES = 3;

    /** Counting stops here. The screen then says "99+", which is enough to know that there is plenty to do. */
    private const MANY = 100;

    private const SPOKE_LAST = "(select c.result from calls c where c.lead_id = leads.id and c.outcome = 'connected' order by c.started_at desc, c.id desc limit 1)";

    private const TASK_TYPES = ['Follow up', 'Call'];

    /** Leads that may be called at all, and that nobody else is calling. */
    public static function callable(Builder $q): Builder
    {
        return $q->where('leads.do_not_call', false)->whereRaw('char_length(leads.phone_key) = 10')
            ->whereNotExists(fn ($s) => $s->from('calls as w')->whereColumn('w.lead_id', 'leads.id')->where('w.outcome', 'wrong_number')->whereColumn('w.phone', 'leads.phone'));
    }

    private static function free(User $user): Builder
    {
        return self::callable(Lead::query())->whereNotExists(fn ($s) => $s->from('call_holds as h')->whereColumn('h.lead_id', 'leads.id')
            ->where(fn ($s) => $s->where('h.skip_until', '>', now())->orWhere(fn ($s) => $s->where('h.expires_at', '>', now())->where('h.user_id', '!=', $user->id))));
    }

    /** No attempt or talk since this moment. Missed calls from the customer do not count. */
    private static function quiet(Builder $q, Carbon $since, ?string $after = null): Builder
    {
        return $q->whereNotExists(fn ($s) => $s->from('calls as r')->whereColumn('r.lead_id', 'leads.id')->whereRaw("(r.direction = 'outgoing' or r.outcome = 'connected')")
            ->where('r.started_at', '>', $since)->when($after, fn ($s) => $s->whereColumn('r.started_at', '>=', $after)));
    }

    /** The leads of one kind that this person can call now, in order. */
    public static function of(string $kind, User $user, ?int $listId = null): Builder
    {
        $q = self::free($user)->select('leads.*');
        $recent = now()->subHours(2);
        $late = fn () => $q->where('leads.owner_id', $user->id)->whereNull('leads.closed_at')->where('leads.next_follow_up_at', '<=', now());

        switch ($kind) {
            case 'missed':
                $tasks = fn () => Task::where(['assignee_id' => $user->id, 'status' => 'pending'])->where('due_at', '<=', now())->whereIn('id', Call::whereNotNull('callback_task_id')->select('callback_task_id'));

                return self::quiet($q, now()->subMinutes(30))->whereIn('leads.id', $tasks()->select('lead_id'))->orderBy($tasks()->whereColumn('lead_id', 'leads.id')->selectRaw('min(due_at)'));
            case 'callback':
                return self::quiet($late(), $recent, 'leads.next_follow_up_at')->whereRaw(self::SPOKE_LAST." = 'call_back'")->orderBy('leads.next_follow_up_at');
            case 'new':
                return $q->where(fn ($q) => $q->where('leads.owner_id', $user->id)->when($user->seesAll(), fn ($q) => $q->orWhereNull('leads.owner_id')))
                    ->whereNull('leads.closed_at')->whereNull('leads.booked_at')->whereNull('leads.next_follow_up_at')->where('leads.created_at', '>', now()->subDays(60))
                    ->whereNotExists(fn ($s) => $s->from('calls as r')->whereColumn('r.lead_id', 'leads.id')->whereRaw("(r.direction = 'outgoing' or r.outcome = 'connected')"))->orderByDesc('leads.created_at');
            case 'follow_up':
                $tasks = fn () => Task::where(['assignee_id' => $user->id, 'status' => 'pending'])->whereIn('type', self::TASK_TYPES)->where('due_at', '<=', now())->whereNotNull('lead_id')
                    ->whereNotIn('id', Call::whereNotNull('callback_task_id')->select('callback_task_id'));

                return self::quiet($q, $recent, null)->whereNull('leads.closed_at')->where(fn ($q) => $q
                    ->where(fn ($q) => $q->where('leads.owner_id', $user->id)->where('leads.next_follow_up_at', '<=', now())->whereRaw('coalesce('.self::SPOKE_LAST.", '') <> 'call_back'"))
                    ->orWhereIn('leads.id', $tasks()->select('lead_id')))->orderByRaw('coalesce(leads.next_follow_up_at, now())');
            case 'list':
                return self::quiet($q, $recent)->join('call_list_items as i', 'i.lead_id', '=', 'leads.id')->join('call_lists as cl', 'cl.id', '=', 'i.call_list_id')
                    ->where(['i.user_id' => $user->id, 'i.status' => 'pending', 'cl.status' => 'open'])->where(fn ($q) => $q->whereNull('i.retry_at')->orWhere('i.retry_at', '<=', now()))
                    ->when($listId, fn ($q) => $q->where('cl.id', $listId))->addSelect('i.id as item_id')->orderByRaw('i.retry_at is null')->orderBy('cl.due_on')->orderBy('i.position');
            case 'quotation':
                $quotes = fn ($s) => $s->from('quotations as qt')->whereColumn('qt.lead_id', 'leads.id')->where('qt.status', 'sent')->where('qt.sent_at', '<', now()->subDays(2))->where('qt.valid_until', '>=', today()->toDateString());

                return self::quiet($q, now()->subDay())->where('leads.owner_id', $user->id)->whereNull('leads.closed_at')->whereNull('leads.booked_at')->whereNull('leads.next_follow_up_at')
                    ->whereExists(fn ($s) => $quotes($s)->whereNotExists(fn ($s) => $s->from('calls as t')->whereColumn('t.lead_id', 'leads.id')->where('t.outcome', 'connected')->whereColumn('t.started_at', '>', 'qt.sent_at')))
                    ->orderByDesc('leads.value_paise');
        }
        throw new \InvalidArgumentException($kind);
    }

    public static function counts(User $user): array
    {
        return array_combine(self::KINDS, array_map(fn ($k) => DB::query()->fromSub(self::of($k, $user)->reorder()->select('leads.id')->distinct()->limit(self::MANY), 'q')->count(), self::KINDS));
    }

    /** The lead this person is calling now. */
    public static function current(User $user): ?CallHold
    {
        $hold = CallHold::where('user_id', $user->id)->where('expires_at', '>', now())->latest('id')->first();

        return $hold && Lead::whereKey($hold->lead_id)->where('do_not_call', false)->exists() ? $hold : null;
    }

    /** Hold the next lead for this person. Asking twice gives the same lead. */
    public static function next(User $user, ?string $only = null, ?int $listId = null): ?CallHold
    {
        if ($hold = self::current($user)) {
            return $hold;
        }
        self::release($user);
        foreach ($only ? [$only] : self::KINDS as $kind) {
            foreach (self::of($kind, $user, $listId)->limit(15)->get() as $lead) {
                if (! self::hold($user, $lead->id, $kind, $lead->item_id)) {
                    continue;
                }
                // Somebody may have finished with this lead between the search and the hold.
                if (self::of($kind, $user, $listId)->where('leads.id', $lead->id)->exists()) {
                    return CallHold::where('lead_id', $lead->id)->first();
                }
                self::release($user);
            }
        }

        return null;
    }

    private static function hold(User $user, int $leadId, string $kind, ?int $itemId): bool
    {
        $row = ['user_id' => $user->id, 'kind' => $kind, 'item_id' => $itemId, 'expires_at' => now()->addMinutes(self::HOLD_MINUTES), 'skip_until' => null, 'updated_at' => now()];
        if (CallHold::insertOrIgnore([...$row, 'company_id' => app(Tenant::class)->id(), 'lead_id' => $leadId, 'created_at' => now()])) {
            return true;
        }
        // The row lock lets one person through; the next one then sees the new holder and gets nothing.
        CallHold::where('lead_id', $leadId)->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $user->id)->orWhere('expires_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('skip_until')->orWhere('skip_until', '<=', now()))->toBase()->update($row);

        return CallHold::where(['lead_id' => $leadId, 'user_id' => $user->id])->where('expires_at', '>', now())->exists();
    }

    /** Keep the lead while the call lasts. False when it may not be called any more. */
    public static function dial(User $user, Lead $lead): bool
    {
        $hold = CallHold::where(['lead_id' => $lead->id, 'user_id' => $user->id])->first();
        $hold?->update(['expires_at' => now()->addHour()]);

        return $hold && ! $lead->do_not_call;
    }

    public static function skip(User $user, Lead $lead): void
    {
        CallHold::where(['lead_id' => $lead->id, 'user_id' => $user->id])->toBase()->update(['user_id' => null, 'expires_at' => null, 'skip_until' => now()->addHours(3)]);
    }

    public static function release(User $user): void
    {
        CallHold::where('user_id', $user->id)->delete();
    }

    /** May this person call this lead? It is theirs, or the queue gave it to them from a list or a task. */
    public static function allows(User $user, Lead $lead): bool
    {
        return $user->seesAll() || $lead->owner_id === $user->id || CallHold::where(['lead_id' => $lead->id, 'user_id' => $user->id])->exists();
    }

    /** Try again in three hours, but not in the evening. */
    public static function later(int $tries = 1): Carbon
    {
        $at = now()->addHours(3)->startOfMinute();

        return match (true) {
            $tries >= self::TRIES => now()->addDays(2)->setTime(11, 0),
            $at->hour < 10 => $at->setTime(11, 0),
            $at->hour >= 19 => now()->addDay()->setTime(11, 0),
            default => $at,
        };
    }

    /** Save the result of a call and plan what comes next. False when this lead is no longer held by this person. */
    public static function finish(User $user, Lead $lead, array $data): bool
    {
        return DB::transaction(function () use ($user, $lead, $data) {
            $hold = CallHold::where('lead_id', $lead->id)->lockForUpdate()->first();
            if ($hold?->user_id !== $user->id) {
                return false;
            }
            $result = $data['result'];
            $spoke = in_array($result, ['interested', 'call_back', 'not_interested', 'do_not_call'], true);
            CallLog::typed($lead, ['user_id' => $user->id, 'phone' => $lead->phone, 'direction' => 'outgoing', 'outcome' => $spoke ? 'connected' : $result, 'result' => $spoke ? $result : null,
                'duration_sec' => $spoke ? ($data['duration_sec'] ?? 0) : 0, 'notes' => $data['notes'] ?? null]);
            $lead->log('call', 'Outgoing call: '.($spoke ? 'connected, ' : '').str_replace('_', ' ', $result).(! empty($data['notes']) ? "\n".$data['notes'] : ''));

            $tries = Call::where('lead_id', $lead->id)->where('direction', 'outgoing')->where('started_at', '>', now()->subDays(7))
                ->where('started_at', '>', Call::where(['lead_id' => $lead->id, 'outcome' => 'connected'])->max('started_at') ?? '2000-01-01')->count();
            $at = match ($result) {
                'call_back' => Carbon::parse($data['at']),
                'interested' => isset($data['at']) ? Carbon::parse($data['at']) : now()->addDay()->setTime(11, 0),
                'no_answer', 'busy', 'switched_off' => self::later($tries), default => null,
            };
            $item = $hold->item_id ? CallListItem::whereKey($hold->item_id)->where('status', 'pending')->first() : null;
            self::plan($user, $lead, $result, $at, $item);
            // A promised call-back on a list comes back from the list. Everything else needs an open lead.
            if ($result === 'interested' || ($result === 'call_back' && ! $item)) {
                Leads::reopen($lead, $user);
            }
            // A customer whose move is finished keeps that stage, so a task reminds of the new one.
            if ($result === 'interested' && $lead->closed_at) {
                Task::create(['lead_id' => $lead->id, 'assignee_id' => $lead->owner?->active ? $lead->owner_id : $user->id, 'title' => 'Interested in another move: '.$lead->name, 'type' => 'Follow up', 'due_at' => $at]);
            }
            if ($result === 'not_interested' && ! empty($data['lost_reason_id']) && $lead->loadMissing('stage')->stage->kind === 'open') {
                Leads::moveTo($lead, Stage::where('kind', 'lost')->orderBy('position')->firstOrFail(), $data['lost_reason_id']);
            }
            $hold->delete();

            return true;
        });
    }

    private static function plan(User $user, Lead $lead, string $result, ?Carbon $at, ?CallListItem $item): void
    {
        if (! $lead->owner_id && in_array($result, ['interested', 'call_back'], true)) {
            Leads::assign($lead, $user->id);
        }
        $changes = [];
        // Somebody else's plan for their own lead stays as it is, unless the customer has news for them.
        if ($lead->owner_id === $user->id || ! $lead->owner_id || in_array($result, ['interested', 'do_not_call', 'wrong_number'], true) || $lead->next_follow_up_at?->isPast()) {
            $changes['next_follow_up_at'] = ! $lead->owner_id && in_array($result, ['no_answer', 'busy', 'switched_off'], true) ? null : $at;
        }
        if ($result === 'do_not_call') {
            $changes['do_not_call'] = true;
        }
        if ($changes) {
            $lead->update($changes);
        }

        $mine = fn () => Task::where(['lead_id' => $lead->id, 'status' => 'pending'])->whereIn('type', self::TASK_TYPES)
            ->when($result !== 'do_not_call', fn ($q) => $q->where('due_at', '<=', now()->endOfDay()));
        if (in_array($result, ['no_answer', 'busy', 'switched_off'], true)) {
            // A customer who rang us keeps waiting only a short time.
            $mine()->where('assignee_id', $user->id)->get()->each->update(['due_at' => $at]);
        } else {
            $mine()->when($result !== 'do_not_call' && $result !== 'wrong_number', fn ($q) => $q->where('assignee_id', $user->id))->get()
                ->each->update($result === 'do_not_call' ? ['status' => 'cancelled'] : ['status' => 'done', 'completed_at' => now()]);
        }
        if ($result === 'call_back' && ! $item && $lead->owner_id !== $user->id) {
            Task::create(['lead_id' => $lead->id, 'assignee_id' => $user->id, 'title' => 'Call back '.$lead->name, 'type' => 'Call', 'due_at' => $at]);
        }
        if ($result === 'wrong_number') {
            Task::create(['lead_id' => $lead->id, 'assignee_id' => $lead->owner?->active ? $lead->owner_id : $user->id, 'title' => 'Find the right number for '.$lead->name, 'type' => 'Other', 'due_at' => now()->addDay()->setTime(11, 0)]);
        }

        if ($item) {
            $attempts = min(200, $item->attempts + 1);
            $again = $result === 'call_back' || (in_array($result, ['no_answer', 'busy', 'switched_off'], true) && $attempts < self::TRIES);
            $item->update(['attempts' => $attempts, 'result' => $result, 'retry_at' => $again ? $at : null, ...($again ? [] : ['status' => 'done', 'done_at' => now()])]);
        }
        if (in_array($result, ['do_not_call', 'wrong_number'], true)) {
            CallListItem::where(['lead_id' => $lead->id, 'status' => 'pending'])->update(['status' => 'removed', 'result' => $result, 'done_at' => now()]);
        }
    }
}
