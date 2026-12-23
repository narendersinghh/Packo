<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConditionPhoto extends Record
{
    protected $hidden = ['path'];

    public function report(): BelongsTo
    {
        return $this->belongsTo(ConditionReport::class, 'condition_report_id');
    }
}
