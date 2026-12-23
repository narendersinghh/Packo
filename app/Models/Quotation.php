<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\HasLines;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Quotation extends Record
{
    use Audited, HasLines;

    public const LINE_TYPE = 'quotation';

    protected $hidden = ['token_hash'];

    protected $casts = ['issue_date' => 'date:Y-m-d', 'valid_until' => 'date:Y-m-d', 'move_date' => 'date:Y-m-d', 'sent_at' => 'datetime', 'viewed_at' => 'datetime', 'decided_at' => 'datetime', 'total_cft' => 'float'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function isExpired(): bool
    {
        return in_array($this->status, ['draft', 'sent'], true) && $this->valid_until->endOfDay()->isPast();
    }

    public function label(): string
    {
        return $this->number.($this->version > 1 ? '-R'.$this->version : '');
    }
}
