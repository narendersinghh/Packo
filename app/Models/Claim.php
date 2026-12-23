<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Something damaged or missing on a job. */
class Claim extends Record
{
    use Audited;

    public const STATUSES = ['new', 'checking', 'approved', 'settled', 'rejected'];

    public const SOURCES = ['crew', 'customer', 'staff'];

    public const PROBLEMS = ['damaged' => 'Damaged', 'missing' => 'Missing', 'other' => 'Other problem'];

    protected $casts = ['items' => 'array', 'decided_at' => 'datetime', 'settled_on' => 'date:Y-m-d'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function move(): BelongsTo
    {
        return $this->belongsTo(Move::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(JobPhoto::class);
    }
}
