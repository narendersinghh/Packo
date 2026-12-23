<?php

namespace App\Services;

use App\Models\AiAgent;
use App\Models\AiSession;
use App\Models\Bot;
use App\Models\BotRun;
use App\Models\WaChat;
use App\Models\WaMessage;

/** Decides who answers a customer: a flow that is running, a flow that starts, the AI agent, or a person. Runs under the chat's lock. */
class ChatAnswers
{
    public static function handle(int $chatId, ?int $messageId): void
    {
        $chat = WaChat::find($chatId);
        $message = $messageId ? WaMessage::where(['chat_id' => $chatId, 'direction' => 'in'])->find($messageId) : null;
        if (! $chat || $chat->opted_out_at || ($messageId && ! $message)) {
            return;
        }
        if ($run = BotRun::where('active_chat', $chat->id)->first()) {
            BotRunner::continue($run, $chat, $message);

            return;
        }
        // A message that a flow already used, delivered a second time.
        if (! $message || BotRun::where('chat_id', $chat->id)->where('last_message_id', '>=', $message->id)->exists()) {
            return;
        }
        if ($chat->mode === 'ai') {
            WhatsAppAgent::answer($chat, $message);

            return;
        }
        $new = ! BotRun::where('chat_id', $chat->id)->exists() && ! AiSession::where('chat_id', $chat->id)->exists() && ! self::personWrote($chat, 0);
        if ($bot = self::flow($chat, $message, $new)) {
            BotRunner::start($bot, $chat, $message);
        } elseif ($chat->mode === 'bot') {
            Handover::to($chat, 'off');
        } elseif ($new && AiAgent::current()->onDuty() && ! Ai::problem()) {
            $chat->update(['mode' => 'ai']);
            WhatsAppAgent::answer($chat, $message);
        }
    }

    private static function flow(WaChat $chat, WaMessage $message, bool $new): ?Bot
    {
        $bots = Bot::where('active', true)->orderBy('id')->get();
        $said = mb_strtolower(trim((string) $message->body));
        // Words start a flow only when no person is in the conversation.
        if ($said !== '' && ! WaMessage::where(['chat_id' => $chat->id, 'sender' => 'person'])->where('created_at', '>', now()->subDay())->exists()) {
            $bot = $bots->first(fn ($b) => $b->starts === 'keyword' && in_array($said, array_map(fn ($k) => mb_strtolower(trim($k)), $b->keywords ?? []), true));
        }

        return $bot ?? ($new || $chat->mode === 'bot' ? $bots->firstWhere('starts', 'new_chat') : null);
    }

    /** Whether a member of staff wrote in this chat after the given message. Suggested replies that staff approved do not count. */
    public static function personWrote(WaChat $chat, int $afterId): bool
    {
        return WaMessage::where(['chat_id' => $chat->id, 'sender' => 'person'])->where('id', '>', $afterId)
            ->whereNotIn('id', \App\Models\AiTurn::where('chat_id', $chat->id)->whereNotNull('sent_message_id')->select('sent_message_id'))->exists();
    }
}
