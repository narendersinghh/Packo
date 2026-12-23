<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TripExpense extends Record
{
    public const KINDS = ['diesel' => 'Diesel', 'toll' => 'Toll', 'labour' => 'Labour', 'material' => 'Packing material', 'vendor' => 'Vendor', 'parking' => 'Parking', 'other' => 'Other'];

    protected $hidden = ['path', 'request_key'];

    protected $casts = ['spent_on' => 'date:Y-m-d', 'decided_at' => 'datetime'];

    public function move(): BelongsTo
    {
        return $this->belongsTo(Move::class);
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
