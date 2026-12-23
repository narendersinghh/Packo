<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Vehicle extends Record
{
    use Audited;

    protected $casts = ['active' => 'boolean', 'capacity_cft' => 'float', 'capacity_kg' => 'integer'];

    /** "hr 55-ab 1234" and "HR55AB1234" are the same vehicle. */
    public static function plate(?string $number): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $number));
    }

    public function documents(): HasMany
    {
        return $this->hasMany(VehicleDocument::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }
}
