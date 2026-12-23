<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Builder;

class TaxRule extends Record
{
    use Audited;

    protected $casts = ['confirmed' => 'boolean', 'effective_from' => 'date:Y-m-d', 'effective_to' => 'date:Y-m-d', 'rate' => 'float'];

    public function scopeValidOn(Builder $query, string $date): void
    {
        $query->where('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date));
    }
}
