<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\HasLines;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends Record
{
    use Audited, HasLines;

    public const LINE_TYPE = 'invoice';

    protected $casts = ['issue_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d', 'issued_at' => 'datetime', 'seller' => 'array'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function move(): BelongsTo
    {
        return $this->belongsTo(Move::class);
    }

    public function original(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'original_invoice_id');
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(Invoice::class, 'original_invoice_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    /** draft, unpaid, partial, paid or credited; worked out from the balance, never typed in. */
    public function paymentStatus(): string
    {
        return match (true) {
            $this->status === 'draft' => 'draft',
            $this->type === 'credit_note' => 'issued',
            $this->balance_paise <= 0 => 'paid',
            $this->balance_paise < $this->total_paise => 'partial',
            default => 'unpaid',
        };
    }

    public function creditedPaise(): int
    {
        return (int) $this->creditNotes()->where('status', 'issued')->sum('total_paise');
    }

    public function refreshBalance(): void
    {
        $this->update(['balance_paise' => $this->total_paise - $this->creditedPaise() - (int) $this->allocations()->sum('amount_paise')]);
    }
}
