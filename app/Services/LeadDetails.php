<?php

namespace App\Services;

use App\Models\Lead;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Move details that arrive from a customer's chat, through a bot flow or the AI agent.
 * Only the fields listed here can ever be written this way, and only on the chat's own lead.
 */
class LeadDetails
{
    public const FIELDS = [
        'name' => 'Name', 'email' => 'Email',
        'pickup_address' => 'Pickup address', 'pickup_city' => 'Pickup city', 'pickup_pincode' => 'Pickup PIN code', 'pickup_floor' => 'Pickup floor', 'pickup_lift' => 'Pickup lift',
        'drop_address' => 'Drop address', 'drop_city' => 'Drop city', 'drop_pincode' => 'Drop PIN code', 'drop_floor' => 'Drop floor', 'drop_lift' => 'Drop lift',
        'home_size' => 'Home size', 'move_date' => 'Move date', 'special_items' => 'Special items',
    ];

    private const RULES = [
        'name' => 'string|max:120', 'email' => 'email|max:255', 'address' => 'string|max:300', 'city' => 'string|max:80', 'pincode' => 'digits:6', 'floor' => 'integer|between:-5,120',
        'lift' => 'boolean', 'home_size' => 'string|max:30', 'special_items' => 'string|max:500',
    ];

    /** A value that fits the field, or null when it does not. Accepts what people type, such as "3rd floor" or "15 jan". */
    public static function clean(string $field, mixed $value): mixed
    {
        if (! isset(self::FIELDS[$field]) || ! is_scalar($value)) {
            return null;
        }
        $kind = preg_replace('/^(pickup|drop)_/', '', $field);
        if (is_string($value)) {
            $value = trim(preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $value) ?? '');
            $value = match ($kind) {
                'floor' => self::floor($value), 'lift' => self::yesNo($value), 'move_date' => self::date($value), 'pincode' => preg_replace('/\D/', '', $value), default => $value,
            };
        }
        if ($value === null || $value === '') {
            return null;
        }
        if ($kind === 'move_date') {
            $day = Carbon::parse($value);

            return $day->between(today(), today()->addYears(2)) ? $day->toDateString() : null;
        }

        return Validator::make(['v' => $value], ['v' => self::RULES[$kind]])->passes() ? ($kind === 'lift' ? (bool) $value : ($kind === 'floor' ? (int) $value : $value)) : null;
    }

    private static function floor(string $v): ?int
    {
        if (preg_match('/\b(ground|gf|g)\b/i', $v)) {
            return 0;
        }
        if (preg_match('/\bbasement\b/i', $v)) {
            return -1;
        }

        return preg_match('/-?\d{1,3}/', $v, $m) ? (int) $m[0] : null;
    }

    private static function yesNo(string $v): ?bool
    {
        return match (true) {
            (bool) preg_match('/\b(no|not|nahi|nahin|without|0|false)\b|नहीं|नही/iu', $v) => false,
            (bool) preg_match('/\b(yes|y|yeah|haan|han|ha|hai|there is|available|1|true|lift)\b|हाँ|हां|है/iu', $v) => true,
            default => null,
        };
    }

    /** India writes the day first. A date without a year means the next one to come. */
    private static function date(string $v): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $v : null;
        }
        if (preg_match('/\b(day after tomorrow|parso|parson)\b/i', $v)) {
            return today()->addDays(2)->toDateString();
        }
        if (preg_match('/\b(tomorrow|kal)\b/i', $v)) {
            return today()->addDay()->toDateString();
        }
        if (preg_match('/\b(today|aaj)\b/i', $v)) {
            return today()->toDateString();
        }
        if (preg_match('#\b(\d{1,2})[/.\- ](\d{1,2})(?:[/.\- ](\d{4}|\d{2}))?\b#', $v, $m)) {
            [$day, $month, $year] = [(int) $m[1], (int) $m[2], $m[3] ?? ''];
        } elseif (preg_match('/\b(\d{1,2})(?:st|nd|rd|th)?\s*(?:of\s+)?(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?,?\s*(\d{4})?/i', $v, $m)
            || (preg_match('/\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?\s*(\d{1,2})(?:st|nd|rd|th)?\b,?\s*(\d{4})?/i', $v, $m) && [$m[1], $m[2]] = [$m[2], $m[1]])) {
            [$day, $month, $year] = [(int) $m[1], (int) date('n', strtotime("1 {$m[2]} 2000")), $m[3] ?? ''];
        } else {
            return null;
        }
        $given = $year !== '';
        $year = $given ? (int) $year + (strlen($year) === 2 ? 2000 : 0) : (int) now()->format('Y');
        if (! checkdate($month, $day, $year)) {
            return null;
        }
        $date = Carbon::create($year, $month, $day);

        return (! $given && $date->lt(today()) ? $date->addYear() : $date)->toDateString();
    }

    /** What the lead already holds in these fields. */
    public static function known(?Lead $lead): array
    {
        $known = [];
        foreach ($lead ? array_keys(self::FIELDS) : [] as $f) {
            $v = $f === 'special_items' ? self::items($lead->requirements) : ($f === 'move_date' ? $lead->move_date?->toDateString() : $lead->{$f});
            if ($v !== null && $v !== '') {
                $known[$f] = $v;
            }
        }

        return $known;
    }

    private const ITEMS = 'Special items: ';

    private static function items(?string $requirements): ?string
    {
        return preg_match('/^'.self::ITEMS.'(.+)$/m', (string) $requirements, $m) ? trim($m[1]) : null;
    }

    /**
     * Write cleaned values on the lead with a note in its timeline. A value that a person typed is never changed;
     * the note says what the customer wrote instead.
     *
     * @param array $filled what this chat wrote earlier, which it may correct
     * @return array{0: array, 1: array} the values saved now, and $filled with them added
     */
    public static function save(?Lead $lead, array $values, array $filled, string $who): array
    {
        if (! $lead) {
            return [[], $filled];
        }

        return DB::transaction(function () use ($lead, $values, $filled, $who) {
            $lead = Lead::whereKey($lead->id)->lockForUpdate()->first();
            if (! $lead) {
                return [[], $filled];
            }
            $known = self::known($lead);
            $saved = $kept = [];
            foreach (array_intersect_key($values, self::FIELDS) as $f => $v) {
                $v = self::clean($f, $v);
                if ($v === null || (isset($known[$f]) && self::same($known[$f], $v))) {
                    continue;
                }
                // WhatsApp gives new leads a name of its own choice, so a name counts as typed by a person.
                if (isset($known[$f]) && ! (isset($filled[$f]) && self::same($filled[$f], $known[$f]))) {
                    if (! self::same($filled["kept:{$f}"] ?? null, $v)) {
                        $kept[$f] = $v;
                    }

                    continue;
                }
                $saved[$f] = $v;
            }
            if ($saved) {
                $change = array_diff_key($saved, ['special_items' => 1]);
                if (isset($saved['special_items'])) {
                    $line = self::ITEMS.$saved['special_items'];
                    $old = (string) $lead->requirements;
                    $change['requirements'] = isset($known['special_items']) ? preg_replace_callback('/^'.self::ITEMS.'.+$/m', fn () => $line, $old, 1) : trim($old."\n".$line);
                    if (mb_strlen($change['requirements']) > 5000) {
                        unset($change['requirements'], $saved['special_items']);
                    }
                }
                $lead->update($change);
            }
            $list = fn (array $v) => implode("\n", array_map(fn ($f) => self::line($f, $v[$f]), array_keys($v)));
            if ($saved) {
                $lead->log('system', "{$who} filled in from WhatsApp:\n".$list($saved));
            }
            if ($kept) {
                $lead->log('system', "The customer wrote something different on WhatsApp. {$who} did not change the lead:\n".$list($kept));
            }
            foreach ($kept as $f => $v) {
                $filled["kept:{$f}"] = $v;
            }

            return [$saved, [...$filled, ...$saved]];
        });
    }

    private static function same(mixed $a, mixed $b): bool
    {
        return $a !== null && $b !== null && mb_strtolower(trim(self::show($a))) === mb_strtolower(trim(self::show($b)));
    }

    /** For people to read: "Move date: 20 Jan 2027". */
    public static function line(string $field, mixed $v): string
    {
        return self::FIELDS[$field].': '.($field === 'move_date' ? Carbon::parse($v)->format('j M Y') : self::show($v));
    }

    public static function show(mixed $v): string
    {
        return is_bool($v) ? ($v ? 'yes' : 'no') : (string) $v;
    }
}
