<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Lr extends Record
{
    use Audited;

    protected $casts = ['issue_date' => 'date:Y-m-d', 'gross_weight_kg' => 'float'];

    public function move(): BelongsTo
    {
        return $this->belongsTo(Move::class);
    }
}
