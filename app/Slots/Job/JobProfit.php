<?php

namespace App\Slots\Job;

use App\Models\Move;
use App\Services\Profit;

class JobProfit
{
    public static function data(Move $move): ?array
    {
        return auth()->user()->seesAll() ? Profit::of(Move::whereKey($move->id))[$move->id] : null;
    }
}
