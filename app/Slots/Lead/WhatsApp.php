<?php

namespace App\Slots\Lead;

use App\Http\Controllers\InboxController;
use App\Models\Lead;
use App\Models\WaChat;
use App\Models\WaReply;
use App\Services\WhatsApp as Service;

/** The WhatsApp tab of a lead. */
class WhatsApp
{
    public static function data(Lead $lead): ?array
    {
        $chat = Service::chat($lead) ?? WaChat::where('lead_id', $lead->id)->latest('last_message_at')->first();
        $connected = Service::connected();
        if (! $chat && ! $connected) {
            return null;
        }
        // Two leads can share a number. The chat is shown only to people who may read it.
        $hidden = $chat && ! WaChat::visibleTo(auth()->user())->whereKey($chat->id)->exists();

        return ['chat' => $chat && ! $hidden ? InboxController::conversation($chat) : null, 'elsewhere' => $hidden, 'pulse' => Service::pulse(), 'usable' => $chat || Service::phone($lead->phone) !== null,
            'refused' => $lead->do_not_call, 'replies' => WaReply::orderBy('title')->get(['id', 'title', 'body'])];
    }
}
