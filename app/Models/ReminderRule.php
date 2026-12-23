<?php

namespace App\Models;

use App\Models\Concerns\Audited;

class ReminderRule extends Record
{
    use Audited;

    protected $casts = ['active' => 'boolean'];

    public function auditName(): string
    {
        return "{$this->channel} reminder, {$this->days} days";
    }
}
