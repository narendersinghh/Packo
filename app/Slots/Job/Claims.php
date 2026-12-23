<?php

namespace App\Slots\Job;

use App\Models\Claim;
use App\Models\Move;

class Claims
{
    public static function data(Move $move): ?array
    {
        return ['claims' => Claim::where('move_id', $move->id)->latest('id')->get(['id', 'number', 'source', 'status', 'items', 'claimed_paise', 'settled_paise', 'created_at'])];
    }
}
