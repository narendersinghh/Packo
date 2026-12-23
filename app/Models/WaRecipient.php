<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One lead in one campaign. Once a message exists, that message holds the true status. */
class WaRecipient extends Record
{
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(WaCampaign::class, 'campaign_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(WaMessage::class, 'message_id');
    }
}
