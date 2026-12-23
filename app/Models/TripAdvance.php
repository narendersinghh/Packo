<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TripAdvance extends Record
{
    protected $casts = ['given_on' => 'date:Y-m-d', 'voided_at' => 'datetime'];

    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    public function move(): BelongsTo
    {
        return $this->belongsTo(Move::class);
    }
}
