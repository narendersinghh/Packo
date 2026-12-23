<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AcceptedWarning extends Record
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
