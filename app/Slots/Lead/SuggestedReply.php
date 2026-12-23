<?php

namespace App\Slots\Lead;

use App\Http\Controllers\SuggestedReplyController;
use App\Models\Lead;

/** An answer from the AI agent that waits for approval in this lead's WhatsApp chat. */
class SuggestedReply
{
    public static function data(Lead $lead): ?array
    {
        $turn = SuggestedReplyController::waiting()->where('lead_id', $lead->id)->with(['chat', 'lead:id,name', 'message:id,type,body'])->latest('id')->first();

        return $turn ? SuggestedReplyController::row($turn) : null;
    }
}
