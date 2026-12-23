<?php

namespace App\Services;

use App\Models\Bot;
use App\Models\BotRun;
use App\Models\User;
use App\Models\WaChat;
use App\Models\WaMessage;
use App\Support\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Runs a bot flow in a real chat. Every step is saved before the next one starts, so a restart continues where it stopped. */
class BotRunner
{
    /** WhatsApp closes the conversation 24 hours after the customer's last message, so the flow stops waiting a little earlier. */
    private const ANSWER_HOURS = 23;

    public static function start(Bot $bot, WaChat $chat, WaMessage $message): void
    {
        try {
            $run = DB::transaction(function () use ($bot, $chat, $message) {
                $run = BotRun::create(['bot_id' => $bot->id, 'chat_id' => $chat->id, 'active_chat' => $chat->id, 'from_message_id' => $message->id, 'last_message_id' => $message->id,
                    'steps' => $bot->steps, 'state' => BotFlow::start($bot->steps)]);
                $chat->update(['mode' => 'bot', 'bot_state' => ['flow' => $bot->name]]);

                return $run;
            });
        } catch (UniqueConstraintViolationException) {
            return; // The same message was delivered twice.
        }
        self::go($run, $chat);
    }

    /** A new message for a running flow, or no message when its waiting time may be over. */
    public static function continue(BotRun $run, WaChat $chat, ?WaMessage $message): void
    {
        $waiting = $run->state['waiting'] ?? null;
        if ($message && $message->id > $run->last_message_id) {
            // Written before the question was sent, so it is not an answer to it.
            if ($waiting === 'answer' && $message->id > ($run->state['asked'] ?? 0)) {
                self::go($run, $chat, $message);

                return;
            }
            $run->update(['last_message_id' => $message->id]);
        }
        if ($waiting === null || ($waiting === 'time' && $run->resume_at?->isPast())) {
            self::go($run, $chat);
        } elseif ($waiting === 'answer' && $run->resume_at?->isPast()) {
            Handover::release($chat, 'no_answer');
        }
    }

    private static function go(BotRun $run, WaChat $chat, ?WaMessage $message = null): void
    {
        do {
            $chat->refresh();
            if ($chat->opted_out_at || $chat->mode !== 'bot' || ChatAnswers::personWrote($chat, $run->from_message_id)) {
                Handover::release($chat, 'person');

                return;
            }
            $lead = $chat->lead()->first();
            $known = LeadDetails::known($lead) + array_filter($run->filled ?? [], fn ($k) => isset(LeadDetails::FIELDS[$k]), ARRAY_FILTER_USE_KEY)
                + ['name' => $chat->name, 'company' => app(Tenant::class)->company()->name];
            [$state, $effects] = BotFlow::step($run->steps, $run->state, $known, $message ? (string) $message->body : null);

            // The message goes out first, then everything else is saved together with the new state.
            foreach ($effects as $e) {
                if ($e['do'] === 'say') {
                    $mark = 'step '.$state['count'];
                    if ($run->sending === $mark) {
                        continue; // Packo stopped while sending this. It may have arrived, so it is not sent again.
                    }
                    $run->update(['sending' => $mark]);
                    try {
                        $state['asked'] = app(Sender::class)->text($chat, $e['text'], 'bot', $e['buttons'])->id;
                    } catch (Throwable $error) {
                        report_unless($error instanceof \Illuminate\Validation\ValidationException, $error);
                        Handover::to($chat, 'failed');

                        return;
                    }
                }
            }
            $over = DB::transaction(function () use ($run, $chat, $lead, $state, $effects, $message) {
                $change = ['state' => $state, 'sending' => null, 'resume_at' => $state['waiting'] === 'answer' ? now()->addHours(self::ANSWER_HOURS) : null];
                if ($message) {
                    $change['last_message_id'] = $message->id;
                }
                $over = false;
                foreach ($effects as $e) {
                    match ($e['do']) {
                        'save' => $change['filled'] = self::save($run, $lead, $e),
                        'tag' => $lead && count($lead->tags ?? []) < 15 && $lead->update(['tags' => array_values(array_unique([...($lead->tags ?? []), $e['tag']]))]),
                        'assign' => self::assign($chat, $lead, $e['user']),
                        'wait' => $change['resume_at'] = now()->addMinutes($e['minutes']),
                        'person', 'end' => $over = $e,
                        default => null,
                    };
                }
                $run->update($change);
                if ($over) {
                    $over['do'] === 'person' ? Handover::to($chat, $over['reason']) : Handover::release($chat, $over['reason']);
                }

                return (bool) $over;
            });
            $message = null;
        } while (! $over && $run->state['waiting'] === null);
    }

    private static function save(BotRun $run, ?\App\Models\Lead $lead, array $e): array
    {
        [, $filled] = LeadDetails::save($lead, [$e['field'] => $e['value']], $run->filled ?? [], 'The bot flow');

        // Without a lead the answer is kept with the run, so later steps can still use it.
        return $lead ? $filled : [...$filled, $e['field'] => $e['value']];
    }

    /** To the chosen person, or in turn when nobody has the lead yet. */
    private static function assign(WaChat $chat, ?\App\Models\Lead $lead, ?int $userId): void
    {
        $user = $userId ? User::inCompany()->where('active', true)->find($userId) : ($lead?->owner_id || $chat->assignee_id ? null : Leads::nextOwner());
        if ($user) {
            $lead && Leads::assign($lead, $user->id);
            $chat->update(['assignee_id' => $user->id]);
        }
    }
}
