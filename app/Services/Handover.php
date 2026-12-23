<?php

namespace App\Services;

use App\Models\AiSession;
use App\Models\BotRun;
use App\Models\Task;
use App\Models\User;
use App\Models\WaChat;
use Illuminate\Support\Facades\DB;

/** Gives a chat from a bot flow or the AI agent to a person, and makes sure somebody knows. */
class Handover
{
    public const REASONS = [
        'price' => 'asked for a price', 'discount' => 'asked for a discount', 'complaint' => 'has a complaint', 'person' => 'asked for a person', 'unsure' => 'needs an answer from a person',
        'rule' => 'needs an answer from a person', 'limit' => 'wrote many messages', 'unavailable' => 'could not be answered automatically', 'hours' => 'wrote outside the automatic hours',
        'off' => 'wrote after automatic answers were switched off', 'flow' => 'finished the questions', 'not_understood' => 'gave answers the bot did not understand', 'stuck' => 'got stuck in the bot flow',
        'failed' => 'may not have received the last automatic message', 'error' => 'could not be answered because of an error',
    ];

    public static function to(WaChat $chat, string $reason): void
    {
        DB::transaction(function () use ($chat, $reason) {
            self::release($chat, $reason);
            $lead = $chat->lead()->first();
            $about = self::REASONS[$reason] ?? self::REASONS['unsure'];
            $lead?->log('system', "WhatsApp chat given to a person: the customer {$about}.");
            $user = User::inCompany()->where('active', true)->whereKey(array_filter([$chat->assignee_id, $lead?->owner_id]))->orderByRaw('id = ? desc', [$chat->assignee_id ?? 0])->first()
                ?? User::inCompany()->where('active', true)->whereIn('role', ['manager', 'admin'])->orderByRaw("role = 'manager' desc")->orderBy('id')->first();
            $who = $lead->name ?? $chat->name ?? $chat->phone ?? 'A customer';
            // One open reminder for each chat is enough.
            $open = Task::where('status', 'pending')->where('title', 'like', 'Reply on WhatsApp:%')
                ->when($lead, fn ($q) => $q->where('lead_id', $lead->id), fn ($q) => $q->whereNull('lead_id')->where('notes', 'like', "%/inbox/{$chat->id}"))->exists();
            if ($user && ! $open) {
                Task::create(['lead_id' => $lead?->id, 'assignee_id' => $user->id, 'title' => mb_substr("Reply on WhatsApp: {$who} {$about}", 0, 160), 'type' => 'Follow up', 'priority' => 'high', 'due_at' => now(),
                    'notes' => ($chat->phone ? "WhatsApp number: {$chat->phone}\n" : '').url("/inbox/{$chat->id}")]);
            }
        });
    }

    /** End whatever answers this chat automatically. Used on its own when a person has already taken over. */
    public static function release(WaChat $chat, string $reason): void
    {
        BotRun::where('active_chat', $chat->id)->update(['active_chat' => null, 'ended_at' => now(), 'ended_reason' => $reason, 'resume_at' => null]);
        AiSession::where('chat_id', $chat->id)->whereNull('ended_at')->update(['ended_at' => now(), 'ended_reason' => $reason]);
        $chat->update(['mode' => 'person', 'bot_state' => null]);
    }
}
