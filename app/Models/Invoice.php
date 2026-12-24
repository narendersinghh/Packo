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
        if ($this->status === 'draft' || $this->type === 'credit_note') {
            return $this->status === 'draft' ? 'draft' : 'issued';
        }
        // A credit note also lowers the balance, but it is not money that came in.
        $credited = $this->balance_paise < $this->total_paise ? (int) $this->loadMissing('creditNotes')->creditNotes->where('status', 'issued')->sum('total_paise') : 0;
        $received = $this->total_paise - $credited - $this->balance_paise;

        return match (true) {
            $this->balance_paise <= 0 => $received > 0 || ! $credited ? 'paid' : 'credited',
            $received > 0 => 'partial',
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
