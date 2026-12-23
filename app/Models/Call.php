<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Call extends Record
{
    use Audited;

    protected $casts = ['started_at' => 'datetime'];

    public const OUTCOMES = ['connected', 'no_answer', 'busy', 'switched_off', 'wrong_number'];

    public const RESULTS = ['interested', 'call_back', 'not_interested', 'do_not_call'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
