<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A phone that reports its work calls. Only the hash of its token is kept. */
class CallDevice extends Record
{
    protected $casts = ['consent_at' => 'datetime', 'counts_from' => 'datetime', 'paused_at' => 'datetime', 'last_seen_at' => 'datetime', 'removed_at' => 'datetime'];

    protected $hidden = ['token_hash'];

    public function auditName(): string
    {
        return $this->name;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function calls(): HasMany
    {
        return $this->hasMany(Call::class, 'device_id');
    }
}
