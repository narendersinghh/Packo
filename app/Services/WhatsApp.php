<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Lead;
use App\Models\WaChat;
use App\Models\WaMessage;
use Illuminate\Validation\ValidationException;

/** The only way to send WhatsApp messages. Every sender goes through here, so opt-outs and the 24-hour rule always hold. */
class WhatsApp
{
    public static function connected(): bool
    {
        return Connection::for('whats-app') !== null;
    }

    /** Free text. Throws a ValidationException when the chat is closed, opted out or not connected. */
    public static function text(WaChat $chat, string $body, string $sender = 'person', array $buttons = []): WaMessage
    {
        throw ValidationException::withMessages(['body' => 'WhatsApp is not connected yet.']);
    }

    /** An approved template, by its Packo name. Returns null, without an error, when it cannot be sent. */
    public static function template(WaChat|Lead $to, string $template, array $values = [], string $sender = 'system'): ?WaMessage
    {
        return null;
    }
}
