<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The state of a customer's car or bike, written down at pickup and again at delivery. */
class ConditionReport extends Record
{
    private const BOTH = ['lights' => 'Lights and indicators', 'mirrors' => 'Mirrors', 'horn' => 'Horn', 'battery' => 'Battery', 'keys' => 'Keys handed over', 'papers' => 'RC and insurance copy'];

    public const CHECKLIST = [
        'car' => ['front_bumper' => 'Front bumper', 'rear_bumper' => 'Rear bumper', 'bonnet' => 'Bonnet', 'boot' => 'Boot', 'roof' => 'Roof', 'left_doors' => 'Left doors', 'right_doors' => 'Right doors', 'fenders' => 'Fenders',
            'glass' => 'Windscreen and windows', 'wipers' => 'Wipers', 'tyres' => 'Tyres and wheel covers', 'spare_wheel' => 'Spare wheel', 'tools' => 'Jack and tools', 'seats' => 'Seats and carpets', 'dashboard' => 'Dashboard and stereo', ...self::BOTH],
        'bike' => ['tank' => 'Fuel tank', 'handle' => 'Handlebar and levers', 'front_mudguard' => 'Front mudguard', 'rear_mudguard' => 'Rear mudguard', 'side_panels' => 'Side panels', 'seat' => 'Seat', 'exhaust' => 'Silencer', 'engine_guard' => 'Leg and engine guard',
            'tyres' => 'Tyres and rims', 'chain' => 'Chain and cover', 'meter' => 'Meter', 'footrests' => 'Footrests and stand', 'tools' => 'Tool kit', ...self::BOTH],
    ];

    public const STATES = ['ok' => 'Good', 'scratch' => 'Scratched', 'dent' => 'Dented', 'broken' => 'Broken', 'missing' => 'Missing', 'na' => 'Not fitted'];

    public const FUEL = ['empty' => 'Empty', 'quarter' => 'Quarter', 'half' => 'Half', 'three_quarter' => 'Three quarters', 'full' => 'Full'];

    protected $casts = ['pickup' => 'array', 'delivery' => 'array', 'pickup_at' => 'datetime', 'delivery_at' => 'datetime'];

    public function auditName(): string
    {
        return trim("{$this->model} {$this->reg_number}");
    }

    public function move(): BelongsTo
    {
        return $this->belongsTo(Move::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(ConditionPhoto::class);
    }

    /** What is worse at delivery than it was at pickup. */
    public function newDamage(): array
    {
        if (! $this->pickup || ! $this->delivery) {
            return [];
        }

        return array_keys(array_filter(self::CHECKLIST[$this->kind], fn ($label, $key) => in_array($now = $this->delivery['checks'][$key] ?? 'ok', ['scratch', 'dent', 'broken', 'missing'], true)
            && $now !== ($this->pickup['checks'][$key] ?? 'ok'), ARRAY_FILTER_USE_BOTH));
    }
}
