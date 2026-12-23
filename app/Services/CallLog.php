<?php

namespace App\Services;

use App\Models\Call;
use App\Models\CallDevice;
use App\Models\Lead;
use App\Models\Task;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The two ways a call reaches Packo: a person types the result, or the phone app reports it. Often both happen for
 * one call, in either order, so each side looks for the other's entry and completes it. The phone is right about the
 * time, length and direction; the person is right about what was said.
 */
class CallLog
{
    /** Attempts and talks. A missed call from the customer is neither. */
    public const CONTACT = "(direction = 'outgoing' or outcome = 'connected')";

    public const MISSED = "(direction = 'incoming' and outcome <> 'connected' and outcome <> 'wrong_number')";

    /** Save what a person typed. Call this inside a transaction. */
    public static function typed(Lead $lead, array $data): Call
    {
        Lead::whereKey($lead->id)->lockForUpdate()->value('id');
        $at = Carbon::parse($data['started_at'] ?? now());
        $call = Call::where(['lead_id' => $lead->id, 'user_id' => $data['user_id']])->whereNotNull('device_id')->whereNull('typed_at')
            ->whereBetween('started_at', [$at->copy()->subHours(2), $at->copy()->addMinutes(5)])->latest('started_at')->get()
            ->first(fn (Call $c) => self::same($data['outcome'], $data['direction'], $c->duration_sec > 0, $c->direction));
        if ($call) {
            $call->update(['result' => $data['result'] ?? null, 'notes' => $data['notes'] ?? null, 'typed_at' => now(),
                'outcome' => $call->duration_sec > 0 && $data['outcome'] !== 'wrong_number' ? 'connected' : ($call->direction === 'incoming' && $data['outcome'] !== 'wrong_number' ? 'missed' : $data['outcome'])]);
        } else {
            $call = Call::create([...$data, 'lead_id' => $lead->id, 'started_at' => $at]);
        }
        self::settle($lead);

        return $call;
    }

    /** Could this typed entry and this phone entry be the same call? */
    private static function same(string $outcome, string $typedDirection, bool $talked, string $phoneDirection): bool
    {
        return match (true) {
            $outcome === 'wrong_number' => true,
            $outcome === 'connected' => $talked,
            default => ! $talked && $typedDirection === $phoneDirection,
        };
    }

    /**
     * Save a batch from a phone. Each call has: id, tag, type (outgoing, incoming, missed), started_at (a time), duration_sec.
     * Returns what happened to each: saved, merged, repeat, or ignored.
     */
    public static function fromPhone(CallDevice $device, array $calls): array
    {
        $done = [];
        $byLead = [];
        foreach ($calls as $c) {
            $at = Carbon::createFromTimestampMs($c['started_at'])->timezone(config('app.timezone'))->startOfSecond();
            // The phone's clock may be a little off, but a call from before the person agreed is never kept.
            $fits = $at->gte($device->counts_from->copy()->subMinutes(5)) && $at->lte(now()->addMinutes(10));
            $lead = $fits ? CallTags::lead($c['tag'], $device->user) : null;
            $done[$c['id']] = 'ignored';
            if ($lead) {
                $byLead[$lead->id][] = [...$c, 'at' => $at, 'duration_sec' => $c['type'] === 'missed' ? 0 : $c['duration_sec']];
            }
        }
        foreach ($byLead as $id => $batch) {
            $done = [...$done, ...DB::transaction(fn () => self::savePhoneCalls($device, Lead::whereKey($id)->lockForUpdate()->firstOrFail(), collect($batch)->sortBy('at')->values()))];
        }

        return $done;
    }

    private static function savePhoneCalls(CallDevice $device, Lead $lead, Collection $batch): array
    {
        $done = [];
        $user = $device->user_id;
        $known = Call::where('device_id', $device->id)->whereIn('client_id', $batch->pluck('id'))->pluck('client_id')->flip();
        $batch = $batch->unique('id')->reject(function ($c) use ($known, $lead, $user, &$done) {
            // The same call can also come from a phone that was paired again.
            $repeat = $known->has($c['id']) || Call::where(['lead_id' => $lead->id, 'user_id' => $user, 'started_at' => $c['at']])->whereNotNull('device_id')->exists();

            return $repeat && $done[$c['id']] = 'repeat';
        });
        if ($batch->isEmpty()) {
            return $done;
        }

        $typed = Call::where(['lead_id' => $lead->id, 'user_id' => $user])->whereNull('device_id')
            ->whereBetween('started_at', [$batch->first()['at']->copy()->subMinutes(5), $batch->last()['at']->copy()->addSeconds($batch->max('duration_sec'))->addMinutes(30)])->get()->keyBy('id');
        $pairs = [];
        // Newest first: people type the result just after the call it belongs to.
        foreach ($batch->reverse() as $c) {
            $end = $c['at']->copy()->addSeconds($c['duration_sec']);
            $match = $typed->filter(fn (Call $t) => $t->started_at->between($c['at']->copy()->subMinutes(5), $end->copy()->addMinutes(30))
                && self::same($t->outcome, $t->direction, $c['duration_sec'] > 0, $c['type'] === 'outgoing' ? 'outgoing' : 'incoming'))
                ->sortBy(fn (Call $t) => abs($t->started_at->diffInSeconds($end)))->first();
            if ($match) {
                $pairs[$c['id']] = $match;
                $typed->forget($match->id);
            }
        }

        foreach ($batch as $c) {
            $talked = $c['duration_sec'] > 0;
            $fact = ['direction' => $c['type'] === 'outgoing' ? 'outgoing' : 'incoming', 'duration_sec' => $c['duration_sec'], 'started_at' => $c['at'],
                'source' => 'phone', 'device_id' => $device->id, 'client_id' => $c['id']];
            $outcome = $talked ? 'connected' : ($c['type'] === 'outgoing' ? 'no_answer' : 'missed');
            if ($match = $pairs[$c['id']] ?? null) {
                $match->update([...$fact, 'typed_at' => $match->created_at, 'outcome' => $match->outcome === 'wrong_number' || $outcome === 'no_answer' ? $match->outcome : $outcome]);
                $done[$c['id']] = 'merged';

                continue;
            }
            Call::create([...$fact, 'lead_id' => $lead->id, 'user_id' => $user, 'phone' => $lead->phone, 'outcome' => $outcome]);
            $length = $talked ? ', '.intdiv($c['duration_sec'], 60).'m '.($c['duration_sec'] % 60).'s' : '';
            $lead->log('call', ucfirst($fact['direction']).' call: '.str_replace('_', ' ', $outcome).$length.'. Reported by the phone.', $user);
            $done[$c['id']] = 'saved';
        }
        self::askForCallback($lead, $user);
        self::settle($lead);

        return $done;
    }

    /** A missed call from a lead becomes one task, unless somebody has spoken to them since. */
    private static function askForCallback(Lead $lead, int $userId): void
    {
        $missed = Call::where('lead_id', $lead->id)->whereNotNull('device_id')->whereRaw(self::MISSED)->where('started_at', '>', now()->subDays(7))->latest('started_at')->first();
        if (! $missed || $missed->callback_task_id || $lead->do_not_call
            || Call::where(['lead_id' => $lead->id, 'outcome' => 'connected'])->where('started_at', '>', $missed->started_at)->exists()) {
            return;
        }
        $task = self::callbackTasks($lead)->first();
        if (! $task) {
            $task = Task::create(['lead_id' => $lead->id, 'assignee_id' => $lead->owner?->active ? $lead->owner_id : $userId, 'title' => 'Call back: missed call from '.$lead->name,
                'type' => 'Call', 'priority' => 'high', 'due_at' => $missed->started_at]);
            Automations::fire('call_missed', $lead);
        }
        $missed->update(['callback_task_id' => $task->id]);
    }

    /** Open tasks that were made for missed calls. */
    public static function callbackTasks(Lead $lead)
    {
        return Task::where(['lead_id' => $lead->id, 'status' => 'pending'])->whereIn('id', Call::where('lead_id', $lead->id)->whereNotNull('callback_task_id')->select('callback_task_id'));
    }

    /** Once somebody has spoken to the customer after the missed call, the task to call back is done. */
    private static function settle(Lead $lead): void
    {
        $spoke = Call::where(['lead_id' => $lead->id, 'outcome' => 'connected'])->max('started_at');
        if ($spoke && Call::where('lead_id', $lead->id)->whereNotNull('callback_task_id')->where('started_at', '>', $spoke)->doesntExist()) {
            self::callbackTasks($lead)->get()->each->update(['status' => 'done', 'completed_at' => now()]);
        }
    }
}
