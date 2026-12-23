<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiCall extends Record
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
