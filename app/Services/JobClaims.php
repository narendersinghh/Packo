<?php

namespace App\Services;

use App\Models\Claim;
use App\Models\Move;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Damage and shortage claims. */
class JobClaims
{
    /** What claims cost the company on this job. Counts from the moment a manager approves the amount. */
    public static function settledPaise(Move $move): int
    {
        return (int) Claim::where('move_id', $move->id)->whereIn('status', ['approved', 'settled'])->sum('settled_paise');
    }

    public static function rules(): array
    {
        return ['items' => 'required|array|min:1|max:50', 'items.*.name' => 'required|string|max:160', 'items.*.problem' => ['required', Rule::in(array_keys(Claim::PROBLEMS))],
            'items.*.note' => 'nullable|string|max:300', 'items.*.paise' => 'nullable|integer|min:0|max:9999999999', 'details' => 'nullable|string|max:3000'];
    }

    public const MESSAGES = ['items.required' => 'Add at least one item.', 'items.*.name.required' => 'Write the name of each item.', 'items.*.paise.*' => 'Check the amounts.'];

    /** @param array $data validated with rules() */
    public static function report(Move $move, array $data, string $source, ?string $by, ?string $key = null): Claim
    {
        $same = fn () => $key ? Claim::where(['move_id' => $move->id, 'client_key' => $key])->first() : null;
        if ($claim = $same()) {
            return $claim;
        }
        try {
            return DB::transaction(function () use ($move, $data, $source, $by, $key) {
                $claim = Claim::create([...self::fields($data), 'lead_id' => $move->lead_id, 'move_id' => $move->id, 'number' => Numbers::next('claim'), 'source' => $source, 'reported_by' => $by, 'client_key' => $key]);
                $names = implode(', ', array_column($claim->items, 'name'));
                $move->lead->log('job', mb_substr("Claim {$claim->number} reported by ".($source === 'staff' ? 'staff' : "{$source} ({$by})").": {$names}", 0, 500));
                if ($source !== 'staff') {
                    Moving::askManager($move->lead, "Check damage claim {$claim->number}", $names);
                }

                return $claim;
            });
        } catch (UniqueConstraintViolationException $e) {
            return $same() ?? throw $e;
        }
    }

    /** The total is always the sum of the items. */
    public static function fields(array $data): array
    {
        $items = array_map(fn ($i) => ['name' => $i['name'], 'problem' => $i['problem'], 'note' => $i['note'] ?? null, 'paise' => (int) ($i['paise'] ?? 0)], array_values($data['items']));

        return ['items' => $items, 'details' => $data['details'] ?? null, 'claimed_paise' => array_sum(array_column($items, 'paise'))];
    }
}
