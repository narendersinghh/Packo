<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Feedback extends Record
{
    protected $table = 'feedbacks';

    protected $hidden = ['ip'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function move(): BelongsTo
    {
        return $this->belongsTo(Move::class);
    }
}
