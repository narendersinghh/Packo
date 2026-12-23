<?php

namespace App\Slots\Job;

use App\Models\MaterialItem;
use App\Models\Move;
use App\Services\Stock;

class JobMaterials
{
    public static function data(Move $move): ?array
    {
        $used = Stock::onJob($move);
        $items = MaterialItem::where('active', true)->orWhereIn('id', array_keys($used))->orderBy('name')->get();
        if ($items->isEmpty()) {
            return null;
        }
        $manage = auth()->user()->seesAll();

        return ['items' => $items->map(fn ($m) => $m->only('id', 'name', 'unit', 'stock_qty') + ['used' => $used[$m->id]['qty'] ?? 0, 'low' => $m->low_stock > 0 && $m->isLow()] + ($manage ? ['cost' => $used[$m->id]['value'] ?? 0] : []))];
    }
}
