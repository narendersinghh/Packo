<?php

namespace App\Services;

use App\Models\WaChat;
use App\Models\WaMessage;

/** Sends for the bot flows and the AI agent. A class of its own, so tests can put a recorder in its place. */
class Sender
{
    public function text(WaChat $chat, string $body, string $sender, array $buttons = []): WaMessage
    {
        return WhatsApp::text($chat, $body, $sender, $buttons);
    }
}
