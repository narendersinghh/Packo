<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CallListItem extends Record
{
    protected $casts = ['retry_at' => 'datetime', 'done_at' => 'datetime'];

    public function list(): BelongsTo
    {
        return $this->belongsTo(CallList::class, 'call_list_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
