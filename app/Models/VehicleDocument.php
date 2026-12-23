<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VehicleDocument extends Record
{
    public const KINDS = ['rc' => 'RC', 'insurance' => 'Insurance', 'fitness' => 'Fitness', 'permit' => 'Permit', 'puc' => 'PUC'];

    protected $hidden = ['path', 'reminded'];

    protected $casts = ['expires_on' => 'date:Y-m-d'];

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }
}
