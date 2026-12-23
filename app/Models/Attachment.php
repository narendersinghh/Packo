<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Attachment extends Record
{
    use Audited;

    protected $hidden = ['path'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
