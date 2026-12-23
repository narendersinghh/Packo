<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Move extends Record
{
    use Audited;

    protected $casts = ['packing_date' => 'date:Y-m-d', 'loading_date' => 'date:Y-m-d', 'delivery_date' => 'date:Y-m-d', 'delivered_at' => 'datetime'];

    protected static function booted(): void
    {
        parent::booted();
        static::creating(fn (self $m) => $m->branch_id ??= Lead::withTrashed()->whereKey($m->lead_id)->value('branch_id'));
    }

    public const STATUSES = ['booked', 'packing', 'loaded', 'in_transit', 'delivered', 'closed', 'cancelled'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function lrs(): HasMany
    {
        return $this->hasMany(Lr::class);
    }

    public function packingItems(): HasMany
    {
        return $this->hasMany(PackingItem::class)->orderBy('position');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
