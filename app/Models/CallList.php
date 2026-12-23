<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CallList extends Record
{
    use Audited;

    protected $casts = ['filters' => 'array', 'due_on' => 'date:Y-m-d'];

    public function items(): HasMany
    {
        return $this->hasMany(CallListItem::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
