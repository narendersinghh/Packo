<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The value the customer declares for the journey, and what is charged for the risk. */
class RiskCover extends Record
{
    use Audited;

    protected $hidden = ['decided_ip'];

    protected $casts = ['items' => 'array', 'percent' => 'float', 'policy_date' => 'date:Y-m-d', 'decided_at' => 'datetime'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function move(): BelongsTo
    {
        return $this->belongsTo(Move::class);
    }

    public function auditName(): ?string
    {
        return $this->kindName().' for '.$this->lead?->name;
    }

    public function kindName(): string
    {
        return $this->kind === 'fov' ? "Carrier's risk (FOV)" : 'Transit insurance';
    }

    /** Changes when anything the customer agrees to changes, so nobody accepts figures they did not see. */
    public function fingerprint(): string
    {
        return substr(sha1(json_encode([$this->id, $this->kind, $this->items, $this->declared_paise, $this->charge_paise, $this->insurer, $this->terms])), 0, 16);
    }
}
