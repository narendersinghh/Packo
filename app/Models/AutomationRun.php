<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One automation working through its steps for one lead. */
class AutomationRun extends Record
{
    protected $casts = ['steps' => 'array', 'stops' => 'array', 'state' => 'array', 'next_at' => 'datetime'];

    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function log(): HasMany
    {
        return $this->hasMany(AutomationRunStep::class)->orderBy('position');
    }
}
