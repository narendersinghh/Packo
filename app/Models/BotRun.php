<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BotRun extends Record
{
    protected $casts = ['steps' => 'array', 'state' => 'array', 'filled' => 'array', 'resume_at' => 'datetime', 'ended_at' => 'datetime'];

    public function chat(): BelongsTo
    {
        return $this->belongsTo(WaChat::class, 'chat_id');
    }
}
