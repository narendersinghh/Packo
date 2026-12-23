<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TripSettlement extends Record
{
    protected $casts = ['settled_on' => 'date:Y-m-d'];

    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    public function move(): BelongsTo
    {
        return $this->belongsTo(Move::class);
    }
}
