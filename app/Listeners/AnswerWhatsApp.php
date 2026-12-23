<?php

namespace App\Listeners;

use App\Events\WhatsAppReceived;
use App\Jobs\AnswerChat;
use App\Models\AiAgent;
use App\Models\Bot;

/** Lets a bot flow or the AI agent answer a customer. Laravel finds this class by the event it takes. */
class AnswerWhatsApp
{
    public function handle(WhatsAppReceived $event): void
    {
        $chat = $event->chat;
        if ($chat->opted_out_at || ($chat->mode === 'person' && ! Bot::where('active', true)->exists() && ! AiAgent::current()->active)) {
            return;
        }
        // People often write one thing in several short messages, so the AI waits a moment.
        AnswerChat::dispatch($chat->id, $event->message->id)->delay($chat->mode === 'bot' ? null : 3);
    }
}
