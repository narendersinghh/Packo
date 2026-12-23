<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Survey extends Record
{
    use Audited;

    protected $casts = ['scheduled_at' => 'datetime', 'total_cft' => 'float'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function surveyor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'surveyor_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SurveyItem::class);
    }
}
