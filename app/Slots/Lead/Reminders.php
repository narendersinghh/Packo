<?php

namespace App\Slots\Lead;

use App\Models\Lead;
use App\Models\ReminderRule;

/** The off switch for payment reminders, shown once the company uses them. */
class Reminders
{
    public static function data(Lead $lead): ?array
    {
        return $lead->no_reminders || ReminderRule::where('active', true)->exists() ? ['off' => (bool) $lead->no_reminders] : null;
    }
}
