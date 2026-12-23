<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Attachment extends Record
{
    protected $hidden = ['path'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
