<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** What the receiver signed. It cannot be changed or deleted afterwards. */
class DeliveryProof extends Record
{
    use Audited;

    public const RELATIONS = ['self' => 'Customer', 'family' => 'Family member', 'friend' => 'Friend or neighbour', 'staff' => 'Staff or guard', 'other' => 'Other'];

    protected $hidden = ['signature_path', 'client_key', 'ip'];

    protected $casts = ['packages' => 'array', 'signed_at' => 'datetime'];

    protected static function booted(): void
    {
        parent::booted();
        $locked = fn () => throw new \LogicException('A signed delivery proof cannot be changed.');
        static::updating($locked);
        static::deleting($locked);
    }

    public function auditName(): ?string
    {
        return 'Delivery signed by '.$this->receiver_name;
    }

    public function move(): BelongsTo
    {
        return $this->belongsTo(Move::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(JobPhoto::class);
    }
}
