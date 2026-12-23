<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A payment made or tried at Razorpay. Its money receipt is the linked Payment. */
class OnlinePayment extends Record
{
    protected $casts = ['paid_at' => 'datetime'];

    public function link(): BelongsTo
    {
        return $this->belongsTo(PayLink::class, 'pay_link_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(OnlineRefund::class);
    }
}
