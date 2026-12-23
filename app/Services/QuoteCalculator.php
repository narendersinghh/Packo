<?php

namespace App\Services;

use App\Models\Company;
use App\Support\Tenant;

/** Suggests quotation lines from the company's own rates. Staff can change every line. */
class QuoteCalculator
{
    public static function suggest(array $in): array
    {
        $r = app(Tenant::class)->company()->setting('rates') + Company::DEFAULTS['rates'];
        $cft = (float) $in['cft'];
        $km = (float) $in['km'];
        $stairs = (int) $in['stair_floors'];
        $extraKm = max(0, $km - $r['included_km']);

        $lines = [
            ['Transport'.($km ? " ({$km} km)" : ''), $r['base_charge'] + $extraKm * $r['per_km'] + $cft * $r['transport_per_cft']],
            ['Packing material and packing', $cft * $r['packing_per_cft']],
            ['Loading', $cft * $r['loading_per_cft']],
            ['Unloading', $cft * $r['unloading_per_cft']],
            ["Carrying by stairs ({$stairs} floors)", $cft * $stairs * $r['floor_per_cft']],
            ['Car transport', (int) $in['cars'] * $r['car']],
            ['Bike transport', (int) $in['bikes'] * $r['bike']],
            ['Transit risk cover on declared value', $in['declared_value'] * $r['insurance_percent'] / 100],
        ];

        return array_values(array_map(
            fn ($l) => ['description' => $l[0], 'qty' => 1, 'unit' => 'job', 'rate_paise' => (int) round($l[1]) * 100],
            array_filter($lines, fn ($l) => $l[1] > 0),
        ));
    }
}
