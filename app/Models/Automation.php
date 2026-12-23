<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Services\Automations;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Automation extends Record
{
    use Audited;

    protected $casts = ['settings' => 'array', 'conditions' => 'array', 'steps' => 'array', 'stops' => 'array', 'repeats' => 'boolean', 'active' => 'boolean', 'activated_at' => 'datetime'];

    protected static function booted(): void
    {
        parent::booted();
        static::saved(fn (self $a) => Automations::forget($a->company_id));
        static::deleted(fn (self $a) => Automations::forget($a->company_id));
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRun::class);
    }
}
