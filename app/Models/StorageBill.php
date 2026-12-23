<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One month of storage that was put on an invoice. */
class StorageBill extends Record
{
    protected $casts = ['period_from' => 'date:Y-m-d', 'period_to' => 'date:Y-m-d'];

    public function goods(): BelongsTo
    {
        return $this->belongsTo(StoredGoods::class, 'stored_goods_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
