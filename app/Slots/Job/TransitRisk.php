<?php

namespace App\Slots\Job;

use App\Models\Move;
use App\Models\RiskCover;
use App\Services\Moving;

class TransitRisk
{
    public static function data(Move $move): ?array
    {
        $settings = Moving::settings();
        $survey = $move->lead->surveys()->with('items')->where('total_cft', '>', 0)->latest('id')->first();

        return ['cover' => RiskCover::where('move_id', $move->id)->where('status', '!=', 'replaced')->latest('id')->first(), 'percents' => ['fov' => (float) $settings['fov_percent'], 'insurance' => (float) $settings['insurance_percent']],
            'items' => $survey?->items->where('declared_value_paise', '>', 0)->map(fn ($i) => ['name' => $i->name, 'qty' => $i->qty, 'paise' => $i->declared_value_paise])->values() ?? []];
    }
}
