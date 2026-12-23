<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendorPayment extends Record
{
    protected $casts = ['paid_on' => 'date:Y-m-d', 'voided_at' => 'datetime'];

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function move(): BelongsTo
    {
        return $this->belongsTo(Move::class);
    }
}
