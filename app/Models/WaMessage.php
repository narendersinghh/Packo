<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WaMessage extends Record
{
    protected $casts = ['meta' => 'array'];

    protected $hidden = ['media_path'];

    public function chat(): BelongsTo
    {
        return $this->belongsTo(WaChat::class, 'chat_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
