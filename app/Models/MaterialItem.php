<?php

namespace App\Models;

use App\Models\Concerns\Audited;

class MaterialItem extends Record
{
    use Audited;

    protected $casts = ['active' => 'boolean', 'low_stock' => 'float', 'stock_qty' => 'float', 'stock_value_paise' => 'integer', 'low_told_at' => 'datetime'];

    /** Stock changes have their own list, so they do not fill the activity log. */
    protected $hidden = ['stock_qty', 'stock_value_paise', 'low_told_at'];

    public function isLow(): bool
    {
        return $this->active && $this->stock_qty <= $this->low_stock;
    }
}
