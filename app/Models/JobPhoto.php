<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JobPhoto extends Record
{
    public const STAGES = ['packing', 'loading', 'transit', 'delivery', 'damage', 'paper'];

    protected $hidden = ['path', 'client_key'];

    public function move(): BelongsTo
    {
        return $this->belongsTo(Move::class);
    }
}
