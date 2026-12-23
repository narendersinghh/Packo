<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Email extends Record
{
    protected $casts = ['files' => 'array', 'sent_at' => 'datetime'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
