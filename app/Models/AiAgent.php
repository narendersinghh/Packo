<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Support\Tenant;

/** Settings of the WhatsApp AI agent, one row for each company. */
class AiAgent extends Record
{
    use Audited;

    public const HANDOVER = 'Thank you. A colleague will reply to you here.';

    protected $casts = ['active' => 'boolean', 'days' => 'array'];

    public static function current(): self
    {
        return self::first() ?? new self(['active' => false, 'mode' => 'suggest', 'hours' => 'always', 'days' => [1, 2, 3, 4, 5, 6], 'opens' => '09:30', 'closes' => '19:00', 'max_replies' => 12]);
    }

    public function auditName(): string
    {
        return 'WhatsApp AI agent';
    }

    /** Whether the agent may answer at this time. */
    public function onDuty(): bool
    {
        if (! $this->active) {
            return false;
        }
        $open = in_array(now()->dayOfWeekIso, $this->days ?? [], true) && now()->format('H:i') >= $this->opens && now()->format('H:i') < $this->closes;

        return match ($this->hours) {
            'open' => $open, 'closed' => ! $open, default => true,
        };
    }

    /** Said once, by code, so that every customer knows. */
    public function introduction(): string
    {
        return 'Hello, I am the automatic assistant of '.app(Tenant::class)->company()->name.'.';
    }

    public function handover(): string
    {
        return $this->handover_text ?: self::HANDOVER;
    }
}
