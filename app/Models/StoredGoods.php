<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Goods of one job that are kept in a warehouse. */
class StoredGoods extends Record
{
    use Audited;

    protected $table = 'stored_goods';

    protected $casts = ['started_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'ended_on' => 'date:Y-m-d', 'first_bill_on' => 'date:Y-m-d', 'next_bill_on' => 'date:Y-m-d'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function move(): BelongsTo
    {
        return $this->belongsTo(Move::class);
    }

    public function releases(): HasMany
    {
        return $this->hasMany(StorageRelease::class);
    }

    public function bills(): HasMany
    {
        return $this->hasMany(StorageBill::class);
    }
}
