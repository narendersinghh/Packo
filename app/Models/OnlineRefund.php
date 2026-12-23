<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OnlineRefund extends Record
{
    public function online(): BelongsTo
    {
        return $this->belongsTo(OnlinePayment::class, 'online_payment_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
