<?php

namespace App\Events;

use App\Models\WaChat;
use App\Models\WaMessage;

/** A customer wrote on WhatsApp. The message is saved and the chat is up to date when this fires. */
class WhatsAppReceived
{
    public function __construct(public WaChat $chat, public WaMessage $message) {}
}
