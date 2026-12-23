<?php

namespace App\Services;

use App\Models\Company;
use App\Models\RateCard;
use App\Support\Tenant;

/** Suggests quotation lines from the company's own rates. Staff can change every line. Packo has no prices of its own. */
class QuoteCalculator
{
    /** What an admin can fill in on a rate card, in rupees unless the label says otherwise. */
    public const RATES = [
        'base_charge' => 'Base charge for every move', 'included_km' => 'Distance included in it (km)', 'per_km' => 'Each km after that', 'transport_per_cft' => 'Transport per CFT',
        'packing_per_cft' => 'Packing per CFT', 'loading_per_cft' => 'Loading per CFT', 'unloading_per_cft' => 'Unloading per CFT', 'floor_per_cft' => 'Stairs: per CFT for each floor',
        'labour_per_day' => 'Each worker for one day', 'car' => 'Each car', 'bike' => 'Each bike', 'insurance_percent' => 'Risk cover (% of declared value)',
    ];

    /** @return array{lines: array, missing: array<string>} missing names what was asked for but has no rate */
    public static function suggest(array $in): array
    {
        $card = ! empty($in['card_id']) ? RateCard::where('active', true)->findOrFail($in['card_id']) : RateCard::where('active', true)->orderByDesc('is_default')->orderBy('id')->first();
        // Before the first card is made, the rates entered in Settings still count.
        $r = ($card->rates ?? app(Tenant::class)->company()->setting('rates') ?? []) + Company::DEFAULTS['rates'] + array_fill_keys(array_keys(self::RATES), 0);
        $n = fn (string $key) => (float) ($in[$key] ?? 0);
        [$cft, $km, $stairs, $workers, $days] = [$n('cft'), $n('km'), (int) $n('stair_floors'), (int) $n('workers'), max(1, (int) $n('days'))];
        $vehicle = isset($in['vehicle']) && $in['vehicle'] !== '' ? ($card?->vehicles[(int) $in['vehicle']] ?? null) : null;
        $trips = max(1, (int) $n('trips'));
        $distance = $km ? ' ('.($km + 0).' km)' : '';

        // [description, asked for, amount in rupees]
        $lines = [
            ["Transport{$distance}", $cft > 0 || $km > 0, $r['base_charge'] + max(0, $km - $r['included_km']) * $r['per_km'] + $cft * $r['transport_per_cft']],
            ['Packing material and packing', $cft > 0, $cft * $r['packing_per_cft']],
            ['Loading', $cft > 0, $cft * $r['loading_per_cft']],
            ['Unloading', $cft > 0, $cft * $r['unloading_per_cft']],
            ["Carrying by stairs ({$stairs} floors)", $cft > 0 && $stairs > 0, $cft * $stairs * $r['floor_per_cft']],
            ["Workers ({$workers} for {$days} ".($days === 1 ? 'day)' : 'days)'), $workers > 0, $workers * $days * $r['labour_per_day']],
            ['Car transport', $n('cars') > 0, (int) $n('cars') * $r['car']],
            ['Bike transport', $n('bikes') > 0, (int) $n('bikes') * $r['bike']],
            ['Transit risk cover on declared value', $n('declared_value') > 0, $n('declared_value') * $r['insurance_percent'] / 100],
        ];
        if ($vehicle) {
            $cost = $vehicle['charge'] + max(0, $km - $vehicle['included_km']) * $vehicle['per_km'];
            array_splice($lines, 1, 0, [["Vehicle: {$vehicle['name']}".($trips > 1 ? " ({$trips} trips)" : ''), true, $cost * $trips]]);
        }
        $priced = array_filter($lines, fn ($l) => round($l[2]) > 0);

        return [
            'lines' => array_values(array_map(fn ($l) => ['description' => $l[0], 'qty' => 1, 'unit' => 'job', 'rate_paise' => (int) round($l[2]) * 100], $priced)),
            // A vehicle charge already covers the transport.
            'missing' => array_values(array_map(fn ($l) => $l[0], array_filter($lines, fn ($l) => $l[1] && round($l[2]) <= 0 && ! ($vehicle && str_starts_with($l[0], 'Transport'))))),
        ];
    }
}
