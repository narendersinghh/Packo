<?php

namespace App\Services;

use App\Jobs\RunAutomation;
use App\Models\Activity;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\AutomationRunStep;
use App\Models\Lead;
use App\Models\LostReason;
use App\Models\Stage;
use App\Models\Task;
use App\Models\User;
use App\Models\WaMessage;
use App\Models\WaTemplate;
use App\Support\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Starts automations and works through their steps.
 * Doubles are stopped twice: a run has a key that can exist only once, and each step writes its row before it does anything.
 */
class AutomationRunner
{
    /** Automations may start each other, but not without end. */
    private const DEPTH = 3;

    private const PER_DAY = 10;

    /** The customer's feedback link for the run that is at work. */
    private static string $link = '';

    /** After hours or days of waiting, steps go on only at a decent time. */
    private const DAY = [9, 20];

    public static function start(string $trigger, int $leadId, array $data, array $chain = []): void
    {
        if (count($chain) >= self::DEPTH || ! $lead = Lead::find($leadId)) {
            return;
        }
        foreach (Automation::where(['active' => true, 'trigger' => $trigger])->orderBy('id')->get() as $a) {
            if (! in_array($a->id, $chain, true) && self::fits($a, $data) && self::matches($a->conditions, $lead)) {
                self::begin($a, $lead, $data, $chain);
            }
        }
    }

    private static function fits(Automation $a, array $data): bool
    {
        return match ($a->trigger) {
            'stage_changed' => empty($a->settings['stage_id']) || (int) $a->settings['stage_id'] === (int) ($data['stage_id'] ?? 0),
            'job_status' => empty($a->settings['status']) || $a->settings['status'] === ($data['status'] ?? null),
            'feedback' => empty($a->settings['rating']) || (int) ($data['rating'] ?? 5) <= (int) $a->settings['rating'],
            default => true,
        };
    }

    public static function begin(Automation $a, Lead $lead, array $data, array $chain = []): ?AutomationRun
    {
        $before = AutomationRun::where(['automation_id' => $a->id, 'lead_id' => $lead->id]);
        // One run at a time for a lead, and never many in a day, whatever happens.
        if ((clone $before)->whereIn('status', ['waiting', 'running'])->exists() || (clone $before)->where('created_at', '>', now()->subDay())->count() >= self::PER_DAY) {
            return null;
        }
        $key = "lead:{$lead->id}".($a->repeats ? ':'.$data['key'] : '');
        try {
            $run = AutomationRun::create(['automation_id' => $a->id, 'lead_id' => $lead->id, 'run_key' => mb_substr($key, 0, 100), 'steps' => $a->steps, 'stops' => $a->stops, 'next_at' => now(),
                // A stop such as "booked" means booked from now on, so remember how things are.
                'state' => ['chain' => [...$chain, $a->id], 'booked' => (bool) $lead->booked_at, 'lost' => (bool) $lead->lost_reason_id,
                    // A private link opens without a password, so it is not kept in readable form.
                    'link' => empty($data['link']) ? null : Crypt::encryptString($data['link'])]]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
        RunAutomation::dispatch($run->id);

        return $run;
    }

    /** @param array $conditions all of them must be true */
    public static function matches(array $conditions, Lead $lead): bool
    {
        foreach ($conditions as $c) {
            $value = $c['value'] ?? null;
            $has = match ($c['field']) {
                'booked' => $lead->booked_at ? 'yes' : 'no', 'email' => $lead->email ? 'yes' : 'no', 'move_date' => $lead->move_date ? 'yes' : 'no', 'owner' => $lead->owner_id ? 'yes' : 'no',
                'tag' => array_map(mb_strtolower(...), $lead->tags ?? []), default => $lead->{$c['field']},
            };
            $same = is_array($has) ? in_array(mb_strtolower(trim((string) $value)), $has, true) : mb_strtolower(trim((string) $has)) === mb_strtolower(trim((string) $value));
            $true = match ($c['op']) {
                'is' => $same, 'is_not' => ! $same, 'at_least' => (float) $has >= (float) $value, 'at_most' => (float) $has <= (float) $value, default => false,
            };
            if (! $true) {
                return false;
            }
        }

        return true;
    }

    public static function run(int $runId): void
    {
        // Only one worker gets the run. One that broke off ten minutes ago may be taken over.
        $mine = AutomationRun::whereKey($runId)->where(fn ($q) => $q->where(fn ($q) => $q->where('status', 'waiting')->where('next_at', '<=', now()))
            ->orWhere(fn ($q) => $q->where('status', 'running')->where('updated_at', '<', now()->subMinutes(10))))->update(['status' => 'running', 'updated_at' => now()]);
        if (! $mine) {
            return;
        }
        $run = AutomationRun::with('automation')->findOrFail($runId);
        self::$link = empty($run->state['link']) ? '' : Crypt::decryptString($run->state['link']);
        Automations::within($run->state['chain'], function () use ($run) {
            while (true) {
                $lead = Lead::find($run->lead_id);
                if ($why = self::stopped($run, $lead)) {
                    self::close($run, 'stopped', $why);

                    return;
                }
                if (! $step = $run->steps[$run->position] ?? null) {
                    self::close($run, 'done');

                    return;
                }
                if ($step['do'] === 'wait' && ! AutomationRunStep::where(['automation_run_id' => $run->id, 'position' => $run->position])->exists()) {
                    $until = self::until($step);
                    self::write($run, 'done', 'Waited until '.$until->format('j M, g:i a'));
                    self::update($run, ['status' => 'waiting', 'position' => $run->position + 1, 'next_at' => $until]);

                    return;
                }
                self::step($run, $lead, $step);
                self::update($run, ['position' => $run->position + 1]);
            }
        });
    }

    /** Changes the run only while it is still ours. A person may have stopped it in the meantime. */
    private static function update(AutomationRun $run, array $values): void
    {
        AutomationRun::whereKey($run->id)->where('status', 'running')->update([...$values, 'updated_at' => now()]);
        $run->refresh();
    }

    private static function close(AutomationRun $run, string $status, ?string $note = null): void
    {
        self::update($run, ['status' => $status, 'note' => $note, 'next_at' => null]);
    }

    /** Stop every open run, for example when the automation is switched off. */
    public static function stopAll(Automation $a, string $why): void
    {
        $a->runs()->whereIn('status', ['waiting', 'running'])->update(['status' => 'stopped', 'note' => $why, 'next_at' => null]);
    }

    private static function stopped(AutomationRun $run, ?Lead $lead): ?string
    {
        $on = fn (string $stop) => in_array($stop, $run->stops, true);

        return match (true) {
            $run->status !== 'running' => $run->note ?? 'Stopped.',
            ! $run->automation?->active => 'The automation was switched off.',
            ! $lead => 'The lead was deleted.',
            $on('booked') && ! $run->state['booked'] && (bool) $lead->booked_at => 'The lead was booked.',
            $on('lost') && ! $run->state['lost'] && (bool) $lead->lost_reason_id => 'The lead was lost.',
            $on('replied') && WaMessage::where('direction', 'in')->where('created_at', '>', $run->created_at)->whereHas('chat', fn ($q) => $q->where('lead_id', $lead->id))->exists() => 'The customer wrote on WhatsApp.',
            default => null,
        };
    }

    private static function until(array $step): Carbon
    {
        $at = now()->add((int) $step['amount'].' '.$step['unit']);
        if ($step['unit'] === 'minutes') {
            return $at;
        }

        return match (true) {
            $at->hour < self::DAY[0] => $at->setTime(self::DAY[0], 0), $at->hour >= self::DAY[1] => $at->addDay()->setTime(self::DAY[0], 0), default => $at,
        };
    }

    private static function write(AutomationRun $run, string $result, ?string $detail = null): AutomationRunStep
    {
        return AutomationRunStep::create(['automation_run_id' => $run->id, 'position' => $run->position, 'result' => $result, 'detail' => $detail === null ? null : mb_substr($detail, 0, 500)]);
    }

    private static function step(AutomationRun $run, Lead $lead, array $step): void
    {
        $row = null;
        try {
            if (in_array($step['do'], ['whatsapp', 'email'], true)) {
                // Written before sending. If Packo breaks off in between, the message is not sent a second time.
                $row = self::write($run, 'started');
                $row->update(self::send($step, $lead));
            } else {
                DB::transaction(function () use ($run, $lead, $step) {
                    $row = self::write($run, 'started');
                    $row->update(self::act($run, $step, $lead));
                });
            }
        } catch (Throwable $e) {
            if (! $row && $begun = AutomationRunStep::where(['automation_run_id' => $run->id, 'position' => $run->position])->first()) {
                // This step began in an earlier try.
                if ($begun->result === 'started') {
                    $begun->update(['result' => 'failed', 'detail' => 'Packo was interrupted here. It may have been sent, so it was not sent again.']);
                }

                return;
            }
            $known = $e instanceof ValidationException;
            $known ?: report($e);
            $values = ['result' => 'failed', 'detail' => $known ? mb_substr($e->getMessage(), 0, 500) : 'Something went wrong. The next steps went on.'];
            $row ? $row->update($values) : self::write($run, ...array_values($values));
        }
    }

    /** @return array{result: string, detail: string} */
    private static function send(array $step, Lead $lead): array
    {
        if (self::$link === '' && str_contains(json_encode($step), '{feedback_link}')) {
            return ['result' => 'skipped', 'detail' => 'There is no feedback link. It exists only after a delivery, and not when the customer\'s link is switched off.'];
        }
        if ($step['do'] === 'email') {
            $sent = Mailer::send($lead, self::fill($step['subject'], $lead), self::fill($step['body'], $lead));

            return $sent ? ['result' => 'done', 'detail' => 'Email sent: '.self::fill($step['subject'], $lead)] : ['result' => 'skipped', 'detail' => $lead->email ? 'Email is not connected.' : 'The lead has no email address.'];
        }
        try {
            WhatsApp::sendTemplate($lead, WaTemplate::named($step['template']), array_map(fn ($v) => self::fill((string) $v, $lead), $step['values'] ?? []), 'automation');
        } catch (ValidationException $e) {
            return ['result' => 'skipped', 'detail' => 'WhatsApp message not sent. '.$e->getMessage()];
        }

        return ['result' => 'done', 'detail' => "WhatsApp template \"{$step['template']}\" sent"];
    }

    /** @return array{result: string, detail: string} */
    private static function act(AutomationRun $run, array $step, Lead $lead): array
    {
        $done = fn (string $detail) => ['result' => 'done', 'detail' => $detail];
        $skip = fn (string $detail) => ['result' => 'skipped', 'detail' => $detail];
        $by = "by the automation \"{$run->automation->name}\"";
        switch ($step['do']) {
            case 'task':
            case 'tell':
                $user = self::person($step['user'], $lead);
                if (! $user) {
                    return $skip('There is nobody to give the task to.');
                }
                $title = Str::limit(self::fill($step['title'], $lead), 157);
                Task::create(['lead_id' => $lead->id, 'assignee_id' => $user->id, 'title' => $title, 'type' => $step['type'] ?? 'Other', 'priority' => $step['priority'] ?? 'high', 'due_at' => now()->addHours((int) ($step['hours'] ?? 0))]);
                $lead->log('task', "Task added for {$user->name} {$by}: {$title}");

                return $done(($step['do'] === 'tell' ? 'Told ' : 'Task for ')."{$user->name}: {$title}");
            case 'assign':
                $user = $step['user'] === 'next' ? Leads::nextOwner() : self::person($step['user'], $lead);
                if (! $user) {
                    return $skip('There is nobody available.');
                }
                Leads::assign($lead, $user->id);

                return $done("Assigned to {$user->name}");
            case 'stage':
                $stage = Stage::find($step['stage_id']);
                if (! $stage) {
                    return $skip('That stage no longer exists.');
                }
                $reason = $stage->kind === 'lost' ? LostReason::whereKey($step['lost_reason_id'] ?? 0)->value('id') : null;
                Leads::moveTo($lead->load('stage'), $stage, $reason);

                return $done("Moved to {$stage->name}");
            case 'tag':
                $lead->update(['tags' => array_slice(array_values(array_unique([...($lead->tags ?? []), $step['tag']])), 0, 15)]);

                return $done("Tag \"{$step['tag']}\" added");
        }

        return $skip('Packo does not know this step.');
    }

    /** The owner, or a certain person. When that person has left or there is no owner, an admin gets it, so nothing is forgotten. */
    private static function person(string|int $who, Lead $lead): ?User
    {
        $id = $who === 'owner' ? $lead->owner_id : (int) $who;

        return User::inCompany()->where('active', true)->find($id ?? 0) ?? User::inCompany()->where(['active' => true, 'role' => 'admin'])->orderBy('id')->first();
    }

    public const WORDS = ['name' => 'Customer name', 'number' => 'Lead number', 'from' => 'Pickup city', 'to' => 'Drop city', 'move_date' => 'Moving date', 'owner' => 'Lead owner', 'company' => 'Your company', 'company_phone' => 'Your phone', 'feedback_link' => 'Link to rate the move, only after a delivery'];

    /** Put the lead's details in place of words such as {name}. */
    public static function fill(string $text, Lead $lead): string
    {
        $company = app(Tenant::class)->company();
        $owner = $lead->owner_id ? User::inCompany()->whereKey($lead->owner_id)->value('name') : null;

        return strtr($text, ['{name}' => $lead->name, '{number}' => (string) $lead->number, '{from}' => $lead->pickup_city ?? 'your place', '{to}' => $lead->drop_city ?? 'your new place',
            '{move_date}' => $lead->move_date?->format('j M Y') ?? 'your moving date', '{owner}' => $owner ?? $company->name, '{company}' => $company->name, '{company_phone}' => (string) $company->phone, '{feedback_link}' => self::$link]);
    }

    /** Every minute: go on with runs whose waiting time is over, and look for things that nobody did. */
    public static function tick(): void
    {
        AutomationRun::where(fn ($q) => $q->where(fn ($q) => $q->where('status', 'waiting')->where('next_at', '<=', now()))->orWhere(fn ($q) => $q->where('status', 'running')->where('updated_at', '<', now()->subMinutes(10))))
            ->orderBy('next_at')->limit(500)->pluck('id')->each(fn ($id) => RunAutomation::dispatch($id));
        if (now()->minute % 10 === 0 && now()->hour >= self::DAY[0] && now()->hour < self::DAY[1]) {
            self::look();
        }
    }

    /** The timed triggers. Only what became true after the automation was switched on counts, so old leads are left in peace. */
    public static function look(): void
    {
        foreach (Automation::where('active', true)->whereIn('trigger', Automations::TIMED)->get() as $a) {
            $days = max(1, (int) ($a->settings['days'] ?? 1));
            // Two days back at most, in case the server was off.
            $since = $a->activated_at?->max(now()->subDays(2)) ?? now();
            $leads = Lead::whereNull('closed_at');
            $key = fn (Lead $l) => 'date:'.$l->move_date->toDateString();
            if ($a->trigger === 'move_date') {
                $leads->whereDate('move_date', today()->addDays($days));
            } elseif ($a->trigger === 'follow_up_missed') {
                $late = max(0, (int) ($a->settings['hours'] ?? 0));
                $leads->whereBetween('next_follow_up_at', [$since->copy()->subHours($late), now()->subHours($late)]);
                $key = fn (Lead $l) => 'follow:'.$l->next_follow_up_at->timestamp;
            } else {
                $cut = now()->subDays($days);
                $leads->whereNull('booked_at')->whereDoesntHave('activities', fn ($q) => $q->where('created_at', '>', $cut))
                    ->whereIn('id', Activity::whereBetween('created_at', [$since->copy()->subDays($days), $cut])->select('lead_id'));
                $key = fn (Lead $l) => 'quiet:'.$l->activities()->max('id');
            }
            // Leads that already had this run are left out, so a long list moves on each time.
            $leads->when(! $a->repeats, fn ($q) => $q->whereNotIn('id', $a->runs()->select('lead_id')))->orderBy('id')->each(function (Lead $lead) use ($a, $key) {
                if (self::matches($a->conditions, $lead)) {
                    self::begin($a, $lead, ['key' => $key($lead)]);
                }
            }, 200);
        }
    }
}
