<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiTurn extends Record
{
    protected $casts = ['saved' => 'array', 'decided_at' => 'datetime'];

    public function chat(): BelongsTo
    {
        return $this->belongsTo(WaChat::class, 'chat_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(WaMessage::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
