<?php

namespace App\Slots\Job;

use App\Models\ConditionReport;
use App\Models\Move;

class VehicleCondition
{
    public static function data(Move $move): array
    {
        return ['reports' => ConditionReport::where('move_id', $move->id)->orderBy('id')->get()->map(fn ($r) => $r->only('id', 'kind', 'model', 'reg_number', 'pickup_at', 'delivery_at') + ['worse' => count($r->newDamage())]),
            'expected' => $move->lead?->move_type === 'vehicle'];
    }
}
