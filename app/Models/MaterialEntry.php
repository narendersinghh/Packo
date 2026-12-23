<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaterialEntry extends Record
{
    protected $casts = ['qty' => 'float', 'value_paise' => 'integer', 'entry_date' => 'date:Y-m-d', 'voided_at' => 'datetime'];

    public function item(): BelongsTo
    {
        return $this->belongsTo(MaterialItem::class, 'material_item_id');
    }

    public function move(): BelongsTo
    {
        return $this->belongsTo(Move::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
