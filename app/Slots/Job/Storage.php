<?php

namespace App\Slots\Job;

use App\Models\Move;
use App\Models\StoredGoods;

class Storage
{
    public static function data(Move $move): ?array
    {
        return ['goods' => StoredGoods::where('move_id', $move->id)->with(['releases' => fn ($q) => $q->oldest('id'), 'bills' => fn ($q) => $q->oldest('period_from'), 'bills.invoice:id,number,status,type,total_paise,balance_paise'])->latest('id')->get()
            ->map(function ($g) {
                $bills = $g->bills->map(fn ($b) => $b->only('id', 'period_from', 'period_to', 'amount_paise', 'invoice_id') + ['number' => $b->invoice?->number, 'pay_status' => $b->invoice?->paymentStatus()]);

                return ['bills' => $bills] + $g->toArray();
            }),
            'locations' => StoredGoods::toBase()->distinct()->orderBy('location')->limit(50)->pluck('location')];
    }
}
